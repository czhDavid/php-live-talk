<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Evaluation\Evaluation;
use App\Evaluation\EvaluationRequest;
use App\Evaluation\Selection;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Two runs over the first four fixture answers (1001-1003 human-approved, 1004 human-rejected for
 * a salary): the baseline's rule_7 catches the salary in 1004, the candidate's (a "prompt change")
 * doesn't. Only 1004 changes outcome; agreement drops from 4/4 to 3/4.
 */
final class CompareRunsCommandTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/evaluation';

    protected function setUp(): void
    {
        self::bootKernel();
        (new Filesystem())->remove(self::getContainer()->getParameter('app.evaluation.reports_dir'));
    }

    public function testItListsTheExamplesWhoseOutcomeChangedAndTheMetricDeltas(): void
    {
        $baseline = $this->runWithRule7(catchesSalary: true);
        $candidate = $this->runWithRule7(catchesSalary: false);

        $tester = $this->command();
        $tester->execute(['base' => $baseline, 'candidate' => $candidate]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('1 of 4 examples changed outcome', $display);
        self::assertMatchesRegularExpression('/1004\s+rejected\s+rejected\s+approved\s+yes\s+no/', $display);
        self::assertDoesNotMatchRegularExpression('/^\s+100[123]\s/m', $display);
        self::assertMatchesRegularExpression('/agreement\s+100\.0 %\s+75\.0 %\s+-25\.0 pp/', $display);
        self::assertMatchesRegularExpression('/rejectionRecall\s+100\.0 %\s+0\.0 %\s+-100\.0 pp/', $display);
    }

    public function testItAcceptsPathsToReportFiles(): void
    {
        $baseline = $this->runWithRule7(catchesSalary: true);
        $candidate = $this->runWithRule7(catchesSalary: true);
        $dir = self::getContainer()->getParameter('app.evaluation.reports_dir');

        $tester = $this->command();
        $tester->execute(['base' => $dir.'/'.$baseline.'/report.json', 'candidate' => $dir.'/'.$candidate]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('0 of 4 examples changed outcome', $tester->getDisplay());
    }

    public function testAnUnknownRunFails(): void
    {
        $tester = $this->command();
        $tester->execute(['base' => 'no-such-run', 'candidate' => 'other-run']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('no-such-run', $tester->getDisplay());
    }

    private function runWithRule7(bool $catchesSalary): string
    {
        $model = self::getContainer()->get(ScriptedModel::class);
        $model->replyClearForUnscriptedRules();
        $model->replyForRule('rule_7', static fn (string $review): string => $catchesSalary && str_contains($review, '45 000 Kč')
            ? '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Salary."}'
            : '{"ruleId": "rule_7", "outcome": "clear", "evidence": "", "reason": "Nothing found."}');

        return self::getContainer()->get(Evaluation::class)
            ->run(new EvaluationRequest(self::FIXTURES.'/answers.csv', self::FIXTURES.'/label-corrections.csv', new Selection(limit: 4)))
            ->runId;
    }

    private function command(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel))->find('app:evaluate:compare'));
    }
}
