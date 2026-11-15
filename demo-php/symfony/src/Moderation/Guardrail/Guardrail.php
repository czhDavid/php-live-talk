<?php

declare(strict_types=1);

namespace App\Moderation\Guardrail;

use App\Moderation\Dto\GuardrailFinding;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\GuardrailOutcome;
use App\Moderation\Enum\Stage;
use App\Moderation\ModerationException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The injection guardrail: the deterministic pattern check, then the guardrail agent.
 *
 * Fills a Symfony AI gap: Symfony AI has no guardrail feature (and the Bedrock bridge can't pass
 * AWS Bedrock Guardrails). The guardrail is an ordinary agent (`guardrail` in ai.yaml, not
 * `rule_*`, so it is never run as a rule) whose prompt holds no moderation policy, so injected
 * text can't read or steer the policy. The pattern check is the same input processor that is
 * attached to every policy agent.
 */
final readonly class Guardrail
{
    public function __construct(
        private InjectionPatternProcessor $patterns,
        #[Autowire(service: 'ai.agent.guardrail')]
        private AgentInterface $agent,
    ) {
    }

    /**
     * Runs the pattern check alone: no model call.
     */
    public function checkPatterns(string $review): TraceEntry
    {
        $start = hrtime(true);
        $evidence = $this->patterns->detect($review);

        $finding = null === $evidence
            ? new GuardrailFinding(GuardrailOutcome::Clean, '', 'No blatant injection marker.')
            : new GuardrailFinding(GuardrailOutcome::Injection, $evidence, 'Matched a blatant injection pattern.');

        return self::entry(Stage::InjectionCheck, $review, $finding, $start);
    }

    /**
     * @throws ModerationException when the guardrail agent fails; the review is then never approved
     */
    public function checkWithAgent(string $review): TraceEntry
    {
        $start = hrtime(true);

        try {
            $execution = $this->agent->call(
                new MessageBag(Message::ofUser($review)),
                ['response_format' => GuardrailFinding::class],
            );
            $finding = $execution->asObject(GuardrailFinding::class);
        } catch (\Throwable $e) {
            throw new ModerationException(\sprintf('Guardrail check failed: %s', $e->getMessage()), previous: $e);
        }

        return self::entry(Stage::Guardrail, $review, $finding, $start, $execution);
    }

    private static function entry(Stage $stage, string $review, GuardrailFinding $finding, int $start, ?ResultInterface $result = null): TraceEntry
    {
        return TraceEntry::record($stage->value, TraceEntry::summarize($review), $finding, $finding->outcome->value, $start, $result);
    }
}
