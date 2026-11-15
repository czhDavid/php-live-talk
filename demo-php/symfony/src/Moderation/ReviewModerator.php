<?php

declare(strict_types=1);

namespace App\Moderation;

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

    /**
     * @param ServiceLocator<AgentInterface> $agents every `ai.agent` from ai.yaml, by agent name
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceLocator $agents,
    ) {
    }

    /**
     * @throws ModerationException when a stage fails; the review is then never approved
     */
    public function moderate(string $review): Verdict
    {
        $trace = [];
        $violations = [];
        $borderline = [];

        foreach ($this->ruleAgentNames() as $ruleId) {
            [$finding, $entry] = $this->checkRule($ruleId, $review);
            $trace[] = $entry;

            match ($finding->outcome) {
                RuleOutcome::Violated => $violations[] = new RuleViolation($ruleId, $finding->evidence, $finding->reason),
                // For now a borderline finding still approves; ticket 04 escalates it to human review.
                RuleOutcome::Borderline => $borderline[] = new BorderlineRule($ruleId, $finding->evidence, $finding->reason, BorderlineResolution::NotReviewed),
                RuleOutcome::Clear => null,
            };
        }

        return new Verdict(
            [] === $violations ? Decision::Approved : Decision::Rejected,
            $violations,
            $borderline,
            DecidedBy::Agents,
            $trace,
        );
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

        try {
            // The review always goes in as user content; the system prompt comes from the agent's prompt file.
            $execution = $this->agents->get($ruleId)->call(
                new MessageBag(Message::ofUser($review)),
                ['response_format' => RuleFinding::class],
            );
            $finding = $execution->asObject(RuleFinding::class);
            $tokenUsage = $execution->getMetadata()->get('token_usage');
        } catch (ValidationException $e) {
            throw new ModerationException(\sprintf('Rule check "%s" returned invalid structured output: %s', $ruleId, self::describeViolations($e)), previous: $e);
        } catch (\Throwable $e) {
            throw new ModerationException(\sprintf('Rule check "%s" failed: %s', $ruleId, $e->getMessage()), previous: $e);
        }

        if ($finding->ruleId !== $ruleId) {
            throw new ModerationException(\sprintf('Rule check "%s" returned a finding for another rule.', $ruleId));
        }

        return [$finding, new TraceEntry(
            stage: $ruleId,
            inputSummary: self::summarize($review),
            output: $finding,
            decision: $finding->outcome->value,
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null,
        )];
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

    private static function summarize(string $review): string
    {
        $review = trim((string) preg_replace('/\s+/u', ' ', $review));

        return mb_strlen($review) > 80 ? mb_substr($review, 0, 79).'…' : $review;
    }
}
