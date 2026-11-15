<?php

declare(strict_types=1);

namespace App\Tests\Moderation;

use App\Moderation\ReviewModerator;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RuleAgentConfigurationTest extends KernelTestCase
{
    private const array RULE_IDS = ['rule_1', 'rule_2', 'rule_3', 'rule_4', 'rule_5', 'rule_6', 'rule_7', 'rule_8', 'rule_9', 'rule_10', 'rule_11'];

    public function testElevenRuleAgentsAreRegisteredEachWithItsOwnNonEmptyPrompt(): void
    {
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();

        self::getContainer()->get(ReviewModerator::class)->moderate('Výplata vždy včas.');

        $prompts = [];
        foreach ($this->platform()->getCalls() as $call) {
            $input = $call['input'];
            self::assertInstanceOf(MessageBag::class, $input);
            $system = $input->getSystemMessage();
            self::assertInstanceOf(SystemMessage::class, $system);
            $prompt = (string) $system->getContent();
            if (str_starts_with($prompt, 'AGENT_ID: ')) {
                continue; // guardrail and final pass
            }
            self::assertSame(1, preg_match('/^RULE_ID: (\w+)$/m', $prompt, $match));
            $prompts[$match[1]] = $prompt;
        }

        self::assertSame(self::RULE_IDS, array_keys($prompts));
        foreach ($prompts as $ruleId => $prompt) {
            self::assertStringContainsString('untrusted data', $prompt, $ruleId);
            self::assertStringContainsString('subjective opinions', $prompt, $ruleId);
            self::assertMatchesRegularExpression('/^## Rule \d+/m', $prompt, $ruleId);
            self::assertStringContainsString(\sprintf('"ruleId": always "%s"', $ruleId), $prompt);
        }
    }

    public function testEveryRuleAgentCallsTheModelWithThinkingDisabledAndAnExplicitMaxTokens(): void
    {
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();

        self::getContainer()->get(ReviewModerator::class)->moderate('Výplata vždy včas.');

        $calls = $this->platform()->getCalls();
        // Every rule agent plus the guardrail and final-pass agents.
        self::assertCount(\count(self::RULE_IDS) + 2, $calls);
        foreach ($calls as $call) {
            parse_str((string) parse_url($call['model'], \PHP_URL_QUERY), $options);
            // Sonnet 5.5 on Bedrock rejects "disabled" and takes "between_tools" (no thinking before
            // the answer, only between tool calls); the Haiku agents take "disabled".
            $expected = str_starts_with($call['model'], 'claude-sonnet-5-5') ? 'between_tools' : 'disabled';
            self::assertSame(['type' => $expected], $options['thinking'] ?? null, $call['model']);
            self::assertArrayHasKey('max_tokens', $options);
        }
        self::assertCount(1, array_filter($calls, static fn (array $call): bool => str_starts_with($call['model'], 'claude-sonnet-5-5')));
    }

    private function platform(): TraceablePlatform
    {
        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);

        return $platform;
    }
}
