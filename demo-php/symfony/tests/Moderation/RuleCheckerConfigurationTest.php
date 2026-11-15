<?php

declare(strict_types=1);

namespace App\Tests\Moderation;

use App\Moderation\RuleCheck\AgentRuleChecker;
use App\Moderation\RuleCheck\LayaRuleChecker;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Both rule checkers judge the same policy: every `rule_*` agent has a Laya question, and back.
 */
final class RuleCheckerConfigurationTest extends KernelTestCase
{
    public function testEveryRuleAgentHasALayaQuestionAndBack(): void
    {
        $container = self::getContainer();

        self::assertSame(
            $container->get(AgentRuleChecker::class)->ruleIds(),
            $container->get(LayaRuleChecker::class)->ruleIds(),
        );
    }

    public function testEveryLayaQuestionFitsLayasPerQuestionBudget(): void
    {
        /** @var array<string, array<string, string>> $questions */
        $questions = self::getContainer()->getParameter('app.laya.rule_questions');

        foreach ($questions as $ruleId => $question) {
            self::assertNotSame('', trim($question['instructions'] ?? ''), \sprintf('%s needs instructions.', $ruleId));
            // Laya gives each question 512 tokens; about 4 characters per token leaves room for the review.
            self::assertLessThan(1200, mb_strlen(implode(' ', $question)), \sprintf('%s is too long for Laya.', $ruleId));
        }
    }
}
