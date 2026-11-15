<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ModerateReviewCommandTest extends KernelTestCase
{
    private const string VIOLATED = '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}';

    public function testItPrintsEachTraceStageAndTheVerdictForAReviewArgument(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', self::VIOLATED);

        $tester->execute(['review' => 'Plat 45 000 Kč.']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        foreach (range(1, 11) as $rule) {
            self::assertSame(1, substr_count($display, \sprintf("Stage: rule_%d\n", $rule)), "rule_$rule");
        }
        self::assertStringContainsString('120 in / 30 out', $display);
        self::assertStringContainsString('rejected', $display);
        self::assertStringContainsString('Violated rule_7: "45 000 Kč"', $display);
    }

    public function testItReadsTheReviewFromStdin(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', self::VIOLATED);

        $tester->setInputs(['Plat 45 000 Kč.']);
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Violated rule_7', $tester->getDisplay());
    }

    public function testAModerationFailureExitsWithAnError(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', 'not json');

        $tester->execute(['review' => 'Výplata včas.']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringNotContainsString('approved', $tester->getDisplay());
    }

    private function commandTester(): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:moderate-review'));
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();

        return $tester;
    }
}
