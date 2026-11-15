<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\Dto\CheckedRule;
use App\Moderation\Dto\RuleFinding;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\Stage;
use App\Moderation\ModerationException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Checks each rule with its own Symfony AI agent: the `rule_*` agents in ai.yaml, in natural
 * order, each returning a RuleFinding as validated structured output. Adding a rule takes one
 * agent entry and one prompt file. The default rule checker.
 */
#[AsAlias(RuleChecker::class)]
#[AsTaggedItem('agents')]
final readonly class AgentRuleChecker implements RuleChecker
{
    /**
     * @param ServiceLocator<AgentInterface> $agents every `ai.agent` from ai.yaml, by agent name
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceLocator $agents,
    ) {
    }

    public function check(string $review): iterable
    {
        foreach ($this->ruleIds() as $ruleId) {
            yield $this->checkRule($ruleId, $review);
        }
    }

    /**
     * The `rule_*` agents in natural order.
     *
     * @return list<string>
     */
    public function ruleIds(): array
    {
        $names = array_values(array_filter(
            array_keys($this->agents->getProvidedServices()),
            static fn (string $name): bool => Stage::isRule($name),
        ));
        natsort($names);

        return array_values($names);
    }

    private function checkRule(string $ruleId, string $review): CheckedRule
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

        return new CheckedRule($finding, TraceEntry::record($ruleId, TraceEntry::summarize($review), $finding, $finding->outcome->value, $start, $execution));
    }
}
