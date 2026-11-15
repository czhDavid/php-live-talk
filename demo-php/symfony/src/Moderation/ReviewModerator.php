<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Guardrail\Guardrail;
use App\Moderation\Guardrail\GuardrailFinding;
use App\Moderation\Guardrail\GuardrailOutcome;
use App\Moderation\HumanReview\HumanDecision;
use App\Moderation\HumanReview\HumanRuleDecision;
use App\Moderation\HumanReview\PendingReview;
use App\Moderation\HumanReview\PendingReviewException;
use App\Moderation\HumanReview\PendingReviewIndex;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Entry point of the moderation pipeline: moderate a review, list pending reviews, resolve one.
 *
 * Fills a Symfony AI gap: Symfony AI has no fixed multi-step pipeline (MultiAgent routes to one
 * agent, subagents are model-driven), so this service calls the agents in a fixed order itself,
 * moving a ModerationRun through the `review_moderation` state machine (Symfony Workflow).
 *
 * The store and the index are constructor arguments so the evaluation can pass in-memory ones
 * (Symfony AI's InMemoryMessageStore and InMemoryPendingReviewIndex) and create no real pending reviews.
 */
final readonly class ReviewModerator
{
    private const string RULE_AGENT_PREFIX = 'rule_';

    /**
     * @param ServiceLocator<AgentInterface> $agents every `ai.agent` from ai.yaml, by agent name
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceLocator $agents,
        private Guardrail $guardrail,
        private EmptyReviewShortcut $emptyReviewShortcut,
        private FinalPass $finalPass,
        #[Target('pending_reviews')]
        private MessageStoreInterface $pausedRuns,
        private PendingReviewIndex $pendingReviews,
        private LockFactory $locks,
        #[Target('review_moderation')]
        private WorkflowInterface $workflow,
    ) {
    }

    /**
     * @return Verdict|PendingReview a verdict, or a pending review waiting for a human moderator
     *
     * @throws ModerationException when a stage fails; the review is then never approved
     */
    public function moderate(string $review): ModerationOutcome
    {
        $run = new ModerationRun();
        $trace = [];
        $this->workflow->apply($run, 'screen');

        $early = $this->runGuardrailAndShortcut($review, $trace);
        if ($early instanceof Verdict) {
            $this->workflow->apply($run, 'stop_early');

            return $early;
        }
        if ($early instanceof GuardrailFinding) {
            // An uncertain injection verdict goes to a human before any policy agent sees the text.
            $this->workflow->apply($run, 'escalate_suspicious');

            return $this->pause($review, EscalationReason::GuardrailSuspicious, Decision::Rejected, [], [], [], $trace, \sprintf(
                'The injection guardrail is unsure whether this review is an injection attempt, so no rule checks ran. Evidence: "%s". Reason: %s Ask the moderator to approve or reject the review as a whole.',
                $early->evidence,
                $early->reason,
            ));
        }

        $this->workflow->apply($run, 'check_rules');
        $findings = [];
        $violations = [];
        $borderline = [];

        foreach ($this->ruleAgentNames() as $ruleId) {
            [$finding, $entry] = $this->checkRule($ruleId, $review);
            $trace[] = $entry;
            $findings[] = $finding;

            match ($finding->outcome) {
                RuleOutcome::Violated => $violations[] = new RuleViolation($ruleId, $finding->evidence, $finding->reason),
                RuleOutcome::Borderline => $borderline[] = new BorderlineRule($ruleId, $finding->evidence, $finding->reason, BorderlineResolution::NotReviewed),
                RuleOutcome::Clear => null,
            };
        }

        $provisional = [] === $violations ? Decision::Approved : Decision::Rejected;

        // A borderline finding never approves or rejects silently: the run pauses at the final pass.
        if ([] !== $borderline) {
            $this->workflow->apply($run, 'escalate_borderline');

            return $this->pause($review, EscalationReason::BorderlineFinding, $provisional, $findings, $violations, $borderline, $trace, \sprintf(
                'Rule findings are borderline: %s. Ask the moderator to mark each of them as violated or clear.',
                implode(', ', array_map(static fn (BorderlineRule $rule): string => $rule->ruleId, $borderline)),
            ));
        }

        $this->workflow->apply($run, 'run_final_pass');
        [$finalPass, $trace[]] = $this->finalPass->review($review, $provisional, $findings);

        // On the automatic path the final pass can't flip the decision; disagreement escalates, once.
        if (FinalPassAgreement::Disagree === $finalPass->agreement) {
            $this->workflow->apply($run, 'escalate_disagreement');

            return $this->pause($review, EscalationReason::FinalPassDisagreed, $provisional, $findings, $violations, $borderline, $trace, \sprintf(
                'You disagreed with the provisional decision: %s Ask the moderator to approve or reject the review as a whole.',
                $finalPass->reason,
            ));
        }

        $this->workflow->apply($run, 'decide');

        // Assembled in code from the findings, so no model can rewrite the decision.
        return new Verdict($provisional, $violations, [], DecidedBy::Agents, $trace);
    }

    /**
     * @return list<PendingReview> oldest first
     */
    public function pendingReviews(): array
    {
        return $this->pendingReviews->all();
    }

    /**
     * Resumes a pending review with a human decision. The human decision is authoritative: the
     * verdict is assembled from it in code, and a disagreeing final pass is only recorded in the trace.
     *
     * @throws PendingReviewException when the review is unknown, already resolved, being resolved
     *                                right now, or the decision doesn't fit it
     * @throws ModerationException    when the final pass fails; the review then stays pending
     */
    public function resolve(string $id, HumanDecision $decision): Verdict
    {
        // One resolution at a time per review; a second moderator is turned away, not queued.
        $lock = $this->locks->createLock('pending_review.'.$id);
        if (!$lock->acquire()) {
            throw PendingReviewException::beingResolved($id);
        }

        try {
            $pending = $this->pendingReviews->get($id)
                ?? throw $this->pendingReviews->wasResolved($id) ? PendingReviewException::alreadyResolved($id) : PendingReviewException::unknown($id);
            [$outcome, $violations, $borderline] = self::applyDecision($pending, $decision);

            $paused = $this->pausedRuns->load(new UuidV7($id));
            if (0 === \count($paused)) {
                throw new ModerationException(\sprintf('The paused run of pending review "%s" is missing from the message store.', $id));
            }

            $run = ModerationRun::awaitingHuman();
            $this->workflow->apply($run, 'resume');
            $trace = $pending->trace;
            $trace[] = new TraceEntry(
                stage: FinalPass::HUMAN_REVIEW_STAGE,
                inputSummary: \sprintf('%s | %s', TraceEntry::summarize($pending->review), $pending->reason->value),
                output: $decision,
                decision: $outcome->value,
                durationMs: 0.0,
                tokenUsage: null,
            );

            // The final pass judges the human's decision; disagreement stays in the trace and is not applied.
            [, $trace[]] = $this->finalPass->resume(
                $paused,
                self::humanAnswer($decision, $outcome),
                \sprintf('%s | human decision: %s', TraceEntry::summarize($pending->review), $outcome->value),
            );
            $this->workflow->apply($run, 'decide');

            $this->pendingReviews->markResolved($id);
            $this->pausedRuns->delete(new UuidV7($id));

            return new Verdict($outcome, $violations, $borderline, DecidedBy::Human, $trace);
        } finally {
            $lock->release();
        }
    }

    /**
     * Saves the paused run and lists it as pending. The final pass is forced to call `ask_human`,
     * which nothing answers, so its execution ends in ExecutionStatus::WaitingForInput.
     *
     * @param list<RuleFinding>    $findings
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline
     * @param list<TraceEntry>     $trace
     */
    private function pause(string $review, EscalationReason $reason, Decision $provisional, array $findings, array $violations, array $borderline, array $trace, string $why): PendingReview
    {
        [$messages, $entry] = $this->finalPass->askHuman($review, $provisional, $findings, $reason, $why);
        $trace[] = $entry;
        $question = $entry->output instanceof HumanReview\HumanReviewRequest ? $entry->output->question : '';

        $pending = new PendingReview(
            id: $messages->getId()->toRfc4122(),
            review: $review,
            reason: $reason,
            provisionalDecision: $provisional,
            violations: $violations,
            borderline: $borderline,
            question: $question,
            trace: $trace,
            createdAt: new \DateTimeImmutable(),
        );

        $this->pausedRuns->save($messages);
        $this->pendingReviews->add($pending);

        return $pending;
    }

    /**
     * @return array{Decision, list<RuleViolation>, list<BorderlineRule>}
     */
    private static function applyDecision(PendingReview $pending, HumanDecision $decision): array
    {
        if (null !== $decision->wholeReview) {
            $resolution = Decision::Approved === $decision->wholeReview ? BorderlineResolution::HumanApprovedReview : BorderlineResolution::HumanRejectedReview;

            return [
                $decision->wholeReview,
                Decision::Approved === $decision->wholeReview ? [] : $pending->violations,
                array_map(static fn (BorderlineRule $rule): BorderlineRule => new BorderlineRule($rule->ruleId, $rule->evidence, $rule->reason, $resolution), $pending->borderline),
            ];
        }

        $borderlineIds = array_map(static fn (BorderlineRule $rule): string => $rule->ruleId, $pending->borderline);
        $decidedIds = array_keys($decision->rules);
        if ([] === $borderlineIds) {
            throw PendingReviewException::invalidDecision('this review has no borderline rules; approve or reject it as a whole.');
        }
        if ([] !== array_diff($borderlineIds, $decidedIds) || [] !== array_diff($decidedIds, $borderlineIds)) {
            throw PendingReviewException::invalidDecision(\sprintf('decide exactly the borderline rules %s.', implode(', ', $borderlineIds)));
        }

        $violations = $pending->violations;
        $borderline = [];
        foreach ($pending->borderline as $rule) {
            $violated = HumanRuleDecision::Violated === $decision->rules[$rule->ruleId];
            $borderline[] = new BorderlineRule($rule->ruleId, $rule->evidence, $rule->reason, $violated ? BorderlineResolution::HumanViolated : BorderlineResolution::HumanCleared);
            if ($violated) {
                $violations[] = new RuleViolation($rule->ruleId, $rule->evidence, $rule->reason);
            }
        }
        usort($violations, static fn (RuleViolation $a, RuleViolation $b): int => strnatcmp($a->ruleId, $b->ruleId));

        return [[] === $violations ? Decision::Approved : Decision::Rejected, $violations, $borderline];
    }

    /**
     * The answer to the pending `ask_human` call, in plain text.
     */
    private static function humanAnswer(HumanDecision $decision, Decision $outcome): string
    {
        $lines = ['Human moderator decision (authoritative):'];
        if (null !== $decision->wholeReview) {
            $lines[] = \sprintf('- the whole review: %s', $decision->wholeReview->value);
        }
        foreach ($decision->rules as $ruleId => $ruleDecision) {
            $lines[] = \sprintf('- %s: %s', $ruleId, $ruleDecision->value);
        }
        if (null !== $decision->note) {
            $lines[] = \sprintf('Note from the moderator: %s', $decision->note);
        }
        $lines[] = \sprintf('Resulting decision: %s', $outcome->value);
        $lines[] = '';
        $lines[] = 'Judge whether the resulting decision is right for the review as a whole. Your judgement is recorded next to the decision; it does not change it.';

        return implode("\n", $lines);
    }

    /**
     * Stages before the rule checks: pattern check, empty-review shortcut, guardrail agent.
     * The shortcut runs before the guardrail agent because it only matches a review that is
     * entirely a "no opinion" phrase, which can't carry an injection; that saves a model call.
     *
     * @param list<TraceEntry> $trace
     *
     * @return Verdict|GuardrailFinding|null a verdict when the review stops here, the guardrail's
     *                                       finding when it is suspicious
     */
    private function runGuardrailAndShortcut(string $review, array &$trace): Verdict|GuardrailFinding|null
    {
        $trace[] = $entry = $this->guardrail->checkPatterns($review);
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
        }

        $trace[] = $entry = $this->emptyReviewShortcut->check($review);
        if (EmptyReviewShortcut::EMPTY === $entry->decision) {
            return new Verdict(Decision::Approved, [], [], DecidedBy::EmptyReviewShortcut, $trace);
        }

        $trace[] = $entry = $this->guardrail->checkWithAgent($review);
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
        }
        if (GuardrailOutcome::Suspicious->value === $entry->decision && $entry->output instanceof GuardrailFinding) {
            return $entry->output;
        }

        return null;
    }

    /**
     * Rule agents are the `rule_*` agents in ai.yaml, in natural order, so adding a rule
     * takes one agent entry and one prompt file.
     *
     * @return list<string>
     */
    private function ruleAgentNames(): array
    {
        $names = array_values(array_filter(
            array_keys($this->agents->getProvidedServices()),
            static fn (string $name): bool => str_starts_with($name, self::RULE_AGENT_PREFIX),
        ));
        natsort($names);

        return array_values($names);
    }

    /**
     * @return array{RuleFinding, TraceEntry}
     */
    private function checkRule(string $ruleId, string $review): array
    {
        $start = hrtime(true);
        $label = \sprintf('Rule check "%s"', $ruleId);

        try {
            // The review always goes in as user content; the system prompt comes from the agent's prompt file.
            $execution = $this->agents->get($ruleId)->call(
                new MessageBag(Message::ofUser($review)),
                ['response_format' => RuleFinding::class],
            );
            $finding = $execution->asObject(RuleFinding::class);
            $tokenUsage = $execution->getMetadata()->get('token_usage');
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure($label, $e);
        }

        if ($finding->ruleId !== $ruleId) {
            throw new ModerationException(\sprintf('%s returned a finding for another rule.', $label));
        }

        return [$finding, new TraceEntry(
            stage: $ruleId,
            inputSummary: TraceEntry::summarize($review),
            output: $finding,
            decision: $finding->outcome->value,
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null,
        )];
    }
}
