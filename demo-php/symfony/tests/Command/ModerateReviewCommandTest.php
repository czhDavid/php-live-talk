<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\ScriptedLaya;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ModerateReviewCommandTest extends KernelTestCase
{
    private const string VIOLATED = '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}';

    public function testItPrintsABorderlineReviewAsWaitingForHumanWithoutAVerdict(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "borderline", "evidence": "kolem čtyřiceti", "reason": "Approximate figure."}');

        $tester->execute(['review' => 'Plat kolem čtyřiceti, ale kolektiv super.']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Waiting for human', $display);
        self::assertStringContainsString('borderline_finding', $display);
        self::assertStringContainsString('Borderline rule_7: "kolem čtyřiceti"', $display);
        self::assertStringContainsString('app:resolve-review', $display);
        self::assertStringContainsString('--rule=rule_7=violated|clear', $display);
        self::assertStringNotContainsString('Verdict', $display);
    }

    public function testItPrintsAFinalPassDisagreementWithItsReason(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForAgent('final_pass', '{"agreement": "disagree", "reason": "The director is one person and is called a thief."}');

        $tester->execute(['review' => 'Technický ředitel je zloděj.']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString("Stage: final_pass\n", $display);
        self::assertStringContainsString('Waiting for human', $display);
        self::assertStringContainsString('final_pass_disagreed', $display);
        self::assertStringContainsString('The director is one person and is called a thief.', $display);
    }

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

    public function testWithTheLayaEngineLayaChecksTheRules(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedLaya::class)->violationProbability('rule_7', 0.9);

        $tester->execute(['review' => 'Plat 45 000 Kč.', '--engine' => 'laya']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString("Stage: rule_7\n", $display);
        self::assertStringContainsString('violationProbability', $display);
        self::assertStringContainsString('Violated rule_7: (Laya scored a 90 % probability that this rule is violated.)', $display);
        self::assertSame([], self::getContainer()->get(ScriptedModel::class)->calledRules());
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

    public function testEachStageIsPrintedAsSoonAsItHasRun(): void
    {
        $tester = $this->commandTester();
        $displayWhenRule7Ran = '';
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', static function () use ($tester, &$displayWhenRule7Ran): string {
            $displayWhenRule7Ran = $tester->getDisplay();

            return self::VIOLATED;
        });

        $tester->execute(['review' => 'Plat 45 000 Kč.']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString("Stage: guardrail\n", $displayWhenRule7Ran);
        self::assertStringContainsString("Stage: rule_6\n", $displayWhenRule7Ran);
        self::assertStringNotContainsString("Stage: rule_7\n", $displayWhenRule7Ran);
        self::assertSame(1, substr_count($tester->getDisplay(), "Stage: rule_7\n"));
    }

    public function testTheStagesCompletedBeforeAFailureAreStillPrinted(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', 'not json');

        $tester->execute(['review' => 'Výplata včas.']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString("Stage: injection_check\n", $display);
        self::assertStringContainsString("Stage: guardrail\n", $display);
        self::assertStringContainsString("Stage: rule_6\n", $display);
        self::assertStringNotContainsString("Stage: rule_7\n", $display);
        self::assertStringContainsString('rule_7', $display, 'the error names the failed stage');
    }

    private function commandTester(): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:moderate-review'));
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();

        return $tester;
    }
}
