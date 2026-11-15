<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Guardrail\Guardrail;
use App\Moderation\Guardrail\GuardrailOutcome;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Entry point of the moderation pipeline.
 *
 * Fills a Symfony AI gap: Symfony AI has no fixed multi-step pipeline (MultiAgent routes to one
 * agent, subagents are model-driven), so this service calls the agents in a fixed order itself.
 */
final readonly class ReviewModerator
{
    private const string RULE_AGENT_PREFIX = 'rule_';
    private const string FINAL_PASS_AGENT = 'final_pass';

    /**
     * @param ServiceLocator<AgentInterface> $agents every `ai.agent` from ai.yaml, by agent name
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceLocator $agents,
        private Guardrail $guardrail,
        private EmptyReviewShortcut $emptyReviewShortcut,
    ) {
    }

    /**
     * @throws ModerationException when a stage fails; the review is then never approved
     */
    public function moderate(string $review): ModerationOutcome
    {
        $trace = [];

        $early = $this->runGuardrailAndShortcut($review, $trace);
        if (null !== $early) {
            return $early;
        }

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

        // A borderline finding never approves or rejects silently. Ticket 05 pauses the run
        // at the final pass (forced `ask_human` tool call) and saves it as a pending review.
        if ([] !== $borderline) {
            return new EscalationRequired(EscalationReason::BorderlineFinding, $provisional, $violations, $borderline, $trace);
        }

        [$finalPass, $entry] = $this->runFinalPass($review, $provisional, $findings);
        $trace[] = $entry;

        // On the automatic path the final pass can't flip the decision; disagreement escalates.
        if (FinalPassAgreement::Disagree === $finalPass->agreement) {
            return new EscalationRequired(EscalationReason::FinalPassDisagreed, $provisional, $violations, $borderline, $trace);
        }

        // Assembled in code from the findings, so no model can rewrite the decision.
        return new Verdict($provisional, $violations, [], DecidedBy::Agents, $trace);
    }

    /**
     * Stages before the rule checks: pattern check, empty-review shortcut, guardrail agent.
     * The shortcut runs before the guardrail agent because it only matches a review that is
     * entirely a "no opinion" phrase, which can't carry an injection; that saves a model call.
     *
     * @param list<TraceEntry> $trace
     *
     * @return Verdict|null a verdict when the review stops here
     */
    private function runGuardrailAndShortcut(string $review, array &$trace): ?Verdict
    {
        $trace[] = $entry = $this->guardrail->checkPatterns($review);
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
        }

        $trace[] = $entry = $this->emptyReviewShortcut->check($review);
        if (EmptyReviewShortcut::EMPTY === $entry->decision) {
            return new Verdict(Decision::Approved, [], [], DecidedBy::EmptyReviewShortcut, $trace);
        }

        // On "suspicious" the pipeline continues for now, with the finding in the trace;
        // ticket 05 routes it to human review.
        $trace[] = $entry = $this->guardrail->checkWithAgent($review);
        if (GuardrailOutcome::Injection->value === $entry->decision) {
            return new Verdict(Decision::Rejected, [], [], DecidedBy::Guardrail, $trace);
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
        // The review always goes in as user content; the system prompt comes from the agent's prompt file.
        [$finding, $tokenUsage] = $this->callStructured($ruleId, \sprintf('Rule check "%s"', $ruleId), $review, RuleFinding::class);

        if ($finding->ruleId !== $ruleId) {
            throw new ModerationException(\sprintf('Rule check "%s" returned a finding for another rule.', $ruleId));
        }

        return [$finding, new TraceEntry(
            stage: $ruleId,
            inputSummary: TraceEntry::summarize($review),
            output: $finding,
            decision: $finding->outcome->value,
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage,
        )];
    }

    /**
     * The final pass sees the whole review with every rule finding and judges the provisional decision.
     * The agent has no `tools:` in ai.yaml on purpose: ticket 05 passes the `ask_human` tool per call,
     * and an agent without a toolbox leaves that tool call pending (ExecutionStatus::WaitingForInput).
     *
     * @param list<RuleFinding> $findings
     *
     * @return array{FinalPassReview, TraceEntry}
     */
    private function runFinalPass(string $review, Decision $provisional, array $findings): array
    {
        $start = hrtime(true);
        [$finalPass, $tokenUsage] = $this->callStructured(
            self::FINAL_PASS_AGENT,
            'Final pass',
            self::finalPassInput($review, $provisional, $findings),
            FinalPassReview::class,
        );

        return [$finalPass, new TraceEntry(
            stage: self::FINAL_PASS_AGENT,
            inputSummary: \sprintf('%s | provisional: %s, %d findings', TraceEntry::summarize($review), $provisional->value, \count($findings)),
            output: $finalPass,
            decision: $finalPass->agreement->value,
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage,
        )];
    }

    /**
     * Plain-text sections rather than JSON: the injection input processor is attached to every agent
     * and treats JSON keys such as `{"outcome":` in user content as a blatant injection.
     *
     * @param list<RuleFinding> $findings
     */
    private static function finalPassInput(string $review, Decision $provisional, array $findings): string
    {
        $lines = [];
        foreach ($findings as $finding) {
            $lines[] = RuleOutcome::Clear === $finding->outcome
                ? \sprintf('- %s: clear. Reason: %s', $finding->ruleId, $finding->reason)
                : \sprintf('- %s: %s. Evidence: "%s". Reason: %s', $finding->ruleId, $finding->outcome->value, $finding->evidence, $finding->reason);
        }

        return \sprintf(
            "## Review\n<review>\n%s\n</review>\n\n## Provisional decision\n%s\n\n## Rule findings\n%s",
            $review,
            $provisional->value,
            implode("\n", $lines),
        );
    }

    /**
     * Calls an agent with structured output and turns every failure into a ModerationException.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return array{T, TokenUsageInterface|null}
     */
    private function callStructured(string $agent, string $label, string $userContent, string $class): array
    {
        try {
            $execution = $this->agents->get($agent)->call(
                new MessageBag(Message::ofUser($userContent)),
                ['response_format' => $class],
            );
            $object = $execution->asObject($class);
            $tokenUsage = $execution->getMetadata()->get('token_usage');
        } catch (ValidationException $e) {
            throw new ModerationException(\sprintf('%s returned invalid structured output: %s', $label, self::describeViolations($e)), previous: $e);
        } catch (\Throwable $e) {
            throw new ModerationException(\sprintf('%s failed: %s', $label, $e->getMessage()), previous: $e);
        }

        return [$object, $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null];
    }

    private static function describeViolations(ValidationException $e): string
    {
        $violations = $e->getViolations();
        if (!$violations instanceof ConstraintViolationListInterface) {
            return $e->getMessage();
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = \sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        return implode('; ', $messages);
    }
}
