<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Enum\BorderlineResolution;
use App\Moderation\Enum\DecidedBy;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use App\Moderation\Enum\FinalPassAgreement;
use App\Moderation\Enum\GuardrailOutcome;
use App\Moderation\Enum\HumanRuleDecision;
use App\Moderation\Enum\PausedBy;
use App\Moderation\Enum\Stage;
use App\Moderation\Enum\StageDecision;
use App\Moderation\Guardrail\Guardrail;
use App\Moderation\Guardrail\GuardrailFinding;
use App\Moderation\HumanReview\HumanDecision;
use App\Moderation\HumanReview\HumanReviewRequest;
use App\Moderation\HumanReview\PendingReview;
use App\Moderation\HumanReview\PendingReviewException;
use App\Moderation\HumanReview\PendingReviewIndex;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Entry point of the moderation pipeline: moderate a review, list pending reviews, resolve one.
 * Each finished stage is dispatched as a TraceEntryRecorded event as it happens.
 *
 * Fills a Symfony AI gap: Symfony AI has no fixed multi-step pipeline (MultiAgent routes to one
 * agent, subagents are model-driven), so this service calls the agents in a fixed order itself,
 * moving a ModerationRun through the `review_moderation` state machine (Symfony Workflow).
 *
 * The evaluation derives a copy with in-memory human-review storage (withHumanReviewStorage():
 * Symfony AI's InMemoryMessageStore and InMemoryPendingReviewIndex), so it creates no real pending reviews.
 */
final readonly class ReviewModerator
{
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
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * The same pipeline with other human-review storage (the evaluation passes in-memory ones).
     */
    public function withHumanReviewStorage(MessageStoreInterface $pausedRuns, PendingReviewIndex $pendingReviews): self
    {
        return new self($this->agents, $this->guardrail, $this->emptyReviewShortcut, $this->finalPass, $pausedRuns, $pendingReviews, $this->locks, $this->workflow, $this->events);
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

            return $this->pauseSuspicious($review, $early, $trace);
        }

        $this->workflow->apply($run, 'check_rules');
        $findings = [];
        foreach ($this->ruleAgentNames() as $ruleId) {
            [$findings[], $entry] = $this->checkRule($ruleId, $review);
            $trace[] = $this->recorded($entry);
        }
        $checks = RuleChecks::fromFindings($findings);
        $provisional = $checks->provisionalDecision();

        // A borderline finding never approves or rejects silently: the run pauses at the final pass.
        if ([] !== $checks->borderline) {
            $this->workflow->apply($run, 'escalate_borderline');

            return $this->pause($review, EscalationReason::BorderlineFinding, $checks, $trace, \sprintf(
                'Rule findings are borderline: %s. Ask the moderator to mark each of them as violated or clear.',
                implode(', ', array_map(static fn (BorderlineRule $rule): string => $rule->ruleId, $checks->borderline)),
            ));
        }

        $this->workflow->apply($run, 'run_final_pass');
        [$finalPass, $entry] = $this->finalPass->review($review, $provisional, $checks->findings);
        $trace[] = $this->recorded($entry);

        // On the automatic path the final pass can't flip the decision; disagreement escalates, once.
        if (FinalPassAgreement::Disagree === $finalPass->agreement) {
            $this->workflow->apply($run, 'escalate_disagreement');

            return $this->pause($review, EscalationReason::FinalPassDisagreed, $checks, $trace, \sprintf(
                'You disagreed with the provisional decision: %s Ask the moderator to approve or reject the review as a whole.',
                $finalPass->reason,
            ));
        }

        $this->workflow->apply($run, 'decide');

        // Assembled in code from the findings, so no model can rewrite the decision.
        return new Verdict($provisional, $checks->violations, [], DecidedBy::Agents, $trace);
    }

    /**
     * @return list<PendingReview> oldest first
     */
    public function pendingReviews(): array
    {
        return $this->pendingReviews->all();
    }

    /**
     * A pending review by id; null when it is unknown or already resolved.
     */
    public function pendingReview(string $id): ?PendingReview
    {
        return $this->pendingReviews->get($id);
    }

    /**
     * Resumes a pending review with a human decision. The human decision is authoritative: the
     * verdict is assembled from it in code, and a disagreeing final pass is only recorded in the trace.
     *
     * @throws PendingReviewException when the review is unknown, already resolved, being resolved
     *                                right now, or the decision doesn't fit it
     * @throws ModerationException    when the final pass fails; the review then stays pending
     *
     * A suspicious review is decided with no final pass (recorded as skipped in the trace), so the
     * text the guardrail was unsure about never reaches a policy agent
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
            $suspicious = EscalationReason::GuardrailSuspicious === $pending->reason;

            $paused = $suspicious ? null : $this->pausedRuns->load(new UuidV7($id));
            if (null !== $paused && 0 === \count($paused)) {
                throw new ModerationException(\sprintf('The paused run of pending review "%s" is missing from the message store.', $id));
            }

            $run = ModerationRun::awaitingHuman();
            $trace = $pending->trace;
            $trace[] = $this->recorded(TraceEntry::record(
                Stage::HumanReview->value,
                \sprintf('%s | %s', TraceEntry::summarize($pending->review), $pending->reason->value),
                $decision,
                $outcome->value,
                hrtime(true),
            ));

            if (null === $paused) {
                // The guardrail was unsure, so no policy agent sees the text: the human decision stands alone.
                $this->workflow->apply($run, 'decide_without_final_pass');
                $trace[] = $this->recorded(TraceEntry::record(
                    Stage::FinalPass->value,
                    \sprintf('%s | human decision: %s', TraceEntry::summarize($pending->review), $outcome->value),
                    new SkippedStage('The guardrail was unsure whether this review is an injection attempt, so no policy agent sees it; the human decision is final.'),
                    StageDecision::Skipped->value,
                    hrtime(true),
                ));
            } else {
                // The final pass judges the human's decision; disagreement stays in the trace and is not applied.
                $this->workflow->apply($run, 'resume');
                [, $entry] = $this->finalPass->resume(
                    $paused,
                    self::humanAnswer($decision, $outcome),
                    \sprintf('%s | human decision: %s', TraceEntry::summarize($pending->review), $outcome->value),
                );
                $trace[] = $this->recorded($entry);
                $this->workflow->apply($run, 'decide');
            }

            $this->pendingReviews->markResolved($id);
            $this->pausedRuns->delete(new UuidV7($id));

            return new Verdict($outcome, $violations, $borderline, DecidedBy::Human, $trace);
        } finally {
            $lock->release();
        }
    }

    /**
     * Saves the paused run and lists it as pending. The final pass is asked to call `ask_human`,
     * which nothing answers, so its execution ends in ExecutionStatus::WaitingForInput.
     *
     * @param list<TraceEntry> $trace
     */
    private function pause(string $review, EscalationReason $reason, RuleChecks $checks, array $trace, string $why): PendingReview
    {
        [$messages, $entry] = $this->finalPass->askHuman($review, $checks->provisionalDecision(), $checks->findings, $reason, $why);
        $trace[] = $this->recorded($entry);
        $question = $entry->output instanceof HumanReviewRequest ? $entry->output->question : '';

        $pending = new PendingReview(
            id: $messages->getId()->toRfc4122(),
            review: $review,
            reason: $reason,
            provisionalDecision: $checks->provisionalDecision(),
            violations: $checks->violations,
            borderline: $checks->borderline,
            question: $question,
            trace: $trace,
            createdAt: new \DateTimeImmutable(),
        );

        $this->pausedRuns->save($messages);
        $this->pendingReviews->add($pending);

        return $pending;
    }

    /**
     * Pauses a review the guardrail is unsure about at pipeline level, with no model call: the
     * policy agents (the final pass included) must never see text that may be an injection.
     * Nothing goes into the message store; the human decides the review as a whole.
     *
     * @param list<TraceEntry> $trace
     */
    private function pauseSuspicious(string $review, GuardrailFinding $finding, array $trace): PendingReview
    {
        $start = hrtime(true);
        $question = \sprintf(
            'The injection guardrail is unsure whether this review is an injection attempt (evidence: "%s"; %s), so no rule checks ran. Approve or reject the review as a whole.',
            $finding->evidence,
            rtrim($finding->reason, '.'),
        );
        $trace[] = $this->recorded(TraceEntry::record(
            Stage::HumanReview->value,
            \sprintf('%s | %s', TraceEntry::summarize($review), EscalationReason::GuardrailSuspicious->value),
            new HumanReviewRequest(EscalationReason::GuardrailSuspicious, $question, PausedBy::Guardrail),
            StageDecision::Waiting->value,
            $start,
        ));

        $pending = new PendingReview(
            id: (new UuidV7())->toRfc4122(),
            review: $review,
            reason: EscalationReason::GuardrailSuspicious,
            provisionalDecision: null,
            violations: [],
            borderline: [],
            question: $question,
            trace: $trace,
            createdAt: new \DateTimeImmutable(),
        );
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
        $trace[] = $entry = $this->recorded($this->guardrail->checkPatterns($review));
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
        }

        $trace[] = $entry = $this->recorded($this->emptyReviewShortcut->check($review));
        if (StageDecision::Empty->value === $entry->decision) {
            return new Verdict(Decision::Approved, [], [], DecidedBy::EmptyReviewShortcut, $trace);
        }

        $trace[] = $entry = $this->recorded($this->guardrail->checkWithAgent($review));
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
        }
        if (GuardrailOutcome::Suspicious->value === $entry->decision && $entry->output instanceof GuardrailFinding) {
            return $entry->output;
        }

        return null;
    }

    /**
     * Announces a finished stage (TraceEntryRecorded) before it joins the trace.
     */
    private function recorded(TraceEntry $entry): TraceEntry
    {
        $this->events->dispatch(new TraceEntryRecorded($entry));

        return $entry;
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
            static fn (string $name): bool => Stage::isRule($name),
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
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure($label, $e);
        }

        if ($finding->ruleId !== $ruleId) {
            throw new ModerationException(\sprintf('%s returned a finding for another rule.', $label));
        }

        return [$finding, TraceEntry::record($ruleId, TraceEntry::summarize($review), $finding, $finding->outcome->value, $start, $execution)];
    }
}
