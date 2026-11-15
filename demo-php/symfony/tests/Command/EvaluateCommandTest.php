<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\FakeBedrock;
use App\Tests\Support\ScriptedLaya;
use App\Tests\Support\ScriptedModel;
use App\Tests\Support\SwitchablePlatform;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EvaluateCommandTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/evaluation';

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();
    }

    public function testItEvaluatesTheFirstExamplesAndPrintsTheHeadlineTable(): void
    {
        $tester = $this->command();

        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--corrections' => self::FIXTURES.'/label-corrections.csv', '--limit' => '3']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/Run id[\s|]+\d{8}-\d{6}-[0-9a-f]{6}/', $display);
        self::assertMatchesRegularExpression('/Examples[\s|]+3/', $display);
        self::assertMatchesRegularExpression('/Agreement[\s|]+100\.0 %/', $display);
        self::assertMatchesRegularExpression('/Escalation rate[\s|]+0\.0 %/', $display);
        self::assertStringContainsString('Duplicates dropped', $display);
        self::assertStringContainsString('Corrections applied', $display);
    }

    public function testItPrintsTheBreakdownsAndTheCorrectionCandidates(): void
    {
        $tester = $this->command();

        // Every rule agent answers "clear", so the human-rejected short answer 1009 is a missed violation.
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--corrections' => self::FIXTURES.'/label-corrections.csv', '--sample' => '4', '--seed' => '7', '--stratify' => true]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/Sample[\s|]+4 \(seed 7, stratified: approved 3, rejected 1\)/', $display);
        self::assertStringContainsString('Per question', $display);
        self::assertMatchesRegularExpression('/^\s+1[78]\s+\d+\s+\d+ \/ \d+/m', $display);
        self::assertStringContainsString('Per text length', $display);
        self::assertMatchesRegularExpression('/^\s+31-150\s+\d+\s+\d+ \/ \d+/m', $display);
    }

    public function testItListsShortDisagreementsAsCandidatesWithoutApplyingThem(): void
    {
        $tester = $this->command();

        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--corrections' => self::FIXTURES.'/label-corrections.csv']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Label correction candidates', $display);
        self::assertMatchesRegularExpression('/1009\s+18\s+25\s+rejected\s+approved\s+approved\s+Vedoucí skladu je hrozný\./u', $display);
    }

    public function testStratifyWithoutASampleIsInvalid(): void
    {
        $tester = $this->command();
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--stratify' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function testItResumesARun(): void
    {
        $tester = $this->command();
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--limit' => '2']);
        preg_match('/Run id[\s|]+(\S+)/', $tester->getDisplay(), $match);

        $resumed = $this->command();
        $resumed->execute(['--resume' => $match[1]]);

        $resumed->assertCommandIsSuccessful();
        self::assertStringContainsString($match[1], $resumed->getDisplay());
        self::assertMatchesRegularExpression('/Examples[\s|]+2/', $resumed->getDisplay());
    }

    public function testItRecordsARunAndReplaysItWithoutModelCalls(): void
    {
        self::getContainer()->get(SwitchablePlatform::class)->useRealBedrock();
        $recording = $this->command();
        $recording->execute(['dataset' => self::FIXTURES.'/answers.csv', '--limit' => '2', '--record' => true]);
        $recording->assertCommandIsSuccessful();
        preg_match('/Run id[\s|]+(\S+)/', $recording->getDisplay(), $match);
        $liveCalls = self::getContainer()->get(FakeBedrock::class)->requestCount();

        $replay = $this->command();
        $replay->execute(['--replay' => $match[1]]);

        $replay->assertCommandIsSuccessful();
        $display = $replay->getDisplay();
        self::assertMatchesRegularExpression('/Mode[\s|]+replay of '.preg_quote($match[1], '/').'/', $display);
        self::assertMatchesRegularExpression('/Examples[\s|]+2/', $display);
        self::assertMatchesRegularExpression('/Estimated cost[\s|]+\$\d+\.\d{4}/', $display);
        self::assertMatchesRegularExpression('/Latency p50 \/ p95[\s|]+\d+ ms \/ \d+ ms/', $display);
        self::assertSame($liveCalls, self::getContainer()->get(FakeBedrock::class)->requestCount());
    }

    public function testReplayingAnUnrecordedRunFails(): void
    {
        $tester = $this->command();
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--limit' => '1']);
        preg_match('/Run id[\s|]+(\S+)/', $tester->getDisplay(), $match);

        $replay = $this->command();
        $replay->execute(['--replay' => $match[1]]);

        self::assertSame(Command::FAILURE, $replay->getStatusCode());
        self::assertStringContainsString('was not recorded (mode: live)', $replay->getDisplay());
    }

    public function testReplayTakesNoOtherSelectionOptions(): void
    {
        $tester = $this->command();
        $tester->execute(['--replay' => 'some-run', '--limit' => '2']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function testAMalformedDatasetFailsWithItsRowNumber(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'eval');
        file_put_contents($path, "1,10,17,\"Dobrý kolektiv.\",SHOW_ANSWER,2026-01-01 08:00:00\n2,10,18,\"Čeká se.\",WAITING,2026-01-01 08:00:00\n");

        $tester = $this->command();
        $tester->execute(['dataset' => $path, '--no-corrections' => true]);
        unlink($path);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('row 2 (line 2): unknown status "WAITING"', $tester->getDisplay());
    }

    public function testItEvaluatesWithLayaCheckingTheRulesAndResumesWithLaya(): void
    {
        $laya = self::getContainer()->get(ScriptedLaya::class);
        $tester = $this->command();

        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--limit' => '2', '--engine' => 'laya']);

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Rule engine[\s|]+Laya decision model/', $tester->getDisplay());
        self::assertNotSame([], $laya->calledRules());
        preg_match('/Run id[\s|]+(\S+)/', $tester->getDisplay(), $match);

        $resumed = $this->command();
        $resumed->execute(['--resume' => $match[1]]);

        $resumed->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Rule engine[\s|]+Laya decision model/', $resumed->getDisplay());
    }

    public function testALayaRunCannotBeRecorded(): void
    {
        $tester = $this->command();
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--limit' => '1', '--engine' => 'laya', '--record' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('A Laya run cannot be recorded', $tester->getDisplay());
    }

    public function testASeedWithoutASampleIsInvalid(): void
    {
        $tester = $this->command();
        $tester->execute(['dataset' => self::FIXTURES.'/answers.csv', '--seed' => '1']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    private function command(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel))->find('app:evaluate'));
    }
}
