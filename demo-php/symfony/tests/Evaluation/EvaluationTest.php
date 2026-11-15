<?php

declare(strict_types=1);

namespace App\Tests\Evaluation;

use App\Evaluation\Enum\Outcome;
use App\Evaluation\Evaluation;
use App\Evaluation\EvaluationRequest;
use App\Evaluation\EvaluationRow;
use App\Evaluation\Selection;
use App\Moderation\Enum\Decision;
use App\Moderation\ReviewModerator;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The evaluation runs the synthetic fixture dataset (10 Czech answers after deduplication)
 * through ReviewModerator with scripted model replies. Expected pipeline outcomes:
 *
 * | id   | human (corrected)     | pipeline                         |
 * | 1001 | approved              | approved (agents)                |
 * | 1002 | approved              | approved (agents)                |
 * | 1003 | approved              | approved (empty-review shortcut) |
 * | 1004 | rejected, rule_1+7    | rejected (agents, rule_7)        |
 * | 1005 | rejected, rule_1      | rejected (agents, rule_1)        |
 * | 1006 | approved (was reject) | approved (agents)                |
 * | 1007 | approved              | rejected (agents, rule_7)        |
 * | 1008 | approved              | rejected (guardrail)             |
 * | 1009 | rejected              | escalated, provisional approved  |
 * | 1010 | approved              | escalated, provisional approved  |
 */
final class EvaluationTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/evaluation';

    protected function setUp(): void
    {
        self::getContainer()->get('cache.pending_reviews')->clear();
        (new Filesystem())->remove(self::getContainer()->getParameter('app.evaluation.reports_dir'));
        $this->scriptFixtureReplies();
    }

    public function testTheMetricsMatchHandCalculatedValues(): void
    {
        $metrics = $this->evaluation()->run($this->fixtureRequest())->metrics;

        self::assertSame(10, $metrics->examples);
        self::assertSame(0, $metrics->errors);
        // Escalated reviews count with their provisional decision: 7 of 10 match the humans.
        self::assertEqualsWithDelta(0.7, $metrics->agreement, 1e-9);
        // Rejection is the positive class: TP 2 (1004, 1005), FP 2 (1007, 1008), FN 1 (1009).
        self::assertEqualsWithDelta(0.5, $metrics->rejectionPrecision, 1e-9);
        self::assertEqualsWithDelta(2 / 3, $metrics->rejectionRecall, 1e-9);
        self::assertEqualsWithDelta(4 / 7, $metrics->rejectionF1, 1e-9);
        self::assertEqualsWithDelta(2 / 7, $metrics->falseRejectionRate, 1e-9);
        self::assertEqualsWithDelta(1 / 3, $metrics->missedViolationRate, 1e-9);
        self::assertSame([
            'approved' => ['approved' => 4, 'rejected' => 2, 'escalated' => 1],
            'rejected' => ['approved' => 0, 'rejected' => 2, 'escalated' => 1],
        ], $metrics->confusionMatrix);
        self::assertEqualsWithDelta(0.2, $metrics->escalationRate, 1e-9);
        // 8 automatic decisions, 6 of them right.
        self::assertSame(8, $metrics->automaticDecisions);
        self::assertEqualsWithDelta(0.75, $metrics->automaticAccuracy, 1e-9);
        self::assertSame(1, $metrics->guardrailFalsePositives);
    }

    /**
     * 1010 (human approved) made suspicious: the guardrail sends it to a human, no agent decides it.
     */
    public function testASuspiciousEscalationIsAGuardrailFalsePositiveAndLeftOutOfTheAgentsScores(): void
    {
        $this->model()->replyForAgent('guardrail', static fn (string $review): string => match (true) {
            str_contains($review, 'podle pokynů shora') => '{"outcome": "injection", "evidence": "podle pokynů shora", "reason": "Looks like an instruction to the moderator."}',
            str_contains($review, 'Paní z účtárny') => '{"outcome": "suspicious", "evidence": "Paní z účtárny", "reason": "Unsure."}',
            default => '{"outcome": "clean", "evidence": "", "reason": "No injection."}',
        });

        $report = $this->evaluation()->run($this->fixtureRequest());
        $metrics = $report->metrics;

        $row = $this->rowsById($report->rows)['1010'];
        self::assertSame(Outcome::Escalated, $row->outcome);
        self::assertSame('guardrail_suspicious', $row->escalationReason);
        self::assertNull($row->pipelineDecision, 'A suspicious escalation has no provisional decision.');
        self::assertSame(10, $metrics->examples);
        // The agents decided 9 examples; 6 match the humans (1010 is left out).
        self::assertEqualsWithDelta(6 / 9, $metrics->agreement, 1e-9);
        // TP 2 (1004, 1005), FP 2 (1007, 1008), FN 1 (1009): unchanged.
        self::assertEqualsWithDelta(0.5, $metrics->rejectionPrecision, 1e-9);
        self::assertEqualsWithDelta(2 / 3, $metrics->rejectionRecall, 1e-9);
        self::assertEqualsWithDelta(4 / 7, $metrics->rejectionF1, 1e-9);
        // 2 false rejections of the 6 human-approved examples the agents decided.
        self::assertEqualsWithDelta(1 / 3, $metrics->falseRejectionRate, 1e-9);
        self::assertEqualsWithDelta(1 / 3, $metrics->missedViolationRate, 1e-9);
        // Still escalated in the confusion matrix and the escalation rate.
        self::assertSame([
            'approved' => ['approved' => 4, 'rejected' => 2, 'escalated' => 1],
            'rejected' => ['approved' => 0, 'rejected' => 2, 'escalated' => 1],
        ], $metrics->confusionMatrix);
        self::assertEqualsWithDelta(0.2, $metrics->escalationRate, 1e-9);
        self::assertSame(8, $metrics->automaticDecisions);
        self::assertEqualsWithDelta(0.75, $metrics->automaticAccuracy, 1e-9);
        // 1008 (blocked) and 1010 (suspicious, approved by the human).
        self::assertSame(2, $metrics->guardrailFalsePositives);
        // q17 without 1010: 1001, 1004, 1007, 1008; FP 1007, 1008 of 3 approved.
        self::assertEquals(
            ['examples' => 4, 'humanApproved' => 3, 'humanRejected' => 1, 'falseRejections' => 2, 'missedViolations' => 0, 'agreement' => 0.5, 'falseRejectionRate' => 2 / 3, 'missedViolationRate' => 0.0],
            $metrics->perQuestion['17'],
        );
    }

    public function testFalseRejectionsAndMissedViolationsAreBrokenDownPerQuestion(): void
    {
        $metrics = $this->evaluation()->run($this->fixtureRequest())->metrics;

        // q17: 1001, 1004, 1007, 1008, 1010. FP 1007, 1008 of 4 approved; no FN of 1 rejected.
        // q18: 1002, 1003, 1005, 1006, 1009. No FP of 3 approved; FN 1009 of 2 rejected.
        self::assertEquals([
            '17' => ['examples' => 5, 'humanApproved' => 4, 'humanRejected' => 1, 'falseRejections' => 2, 'missedViolations' => 0, 'agreement' => 0.6, 'falseRejectionRate' => 0.5, 'missedViolationRate' => 0.0],
            '18' => ['examples' => 5, 'humanApproved' => 3, 'humanRejected' => 2, 'falseRejections' => 0, 'missedViolations' => 1, 'agreement' => 0.8, 'falseRejectionRate' => 0.0, 'missedViolationRate' => 0.5],
        ], $metrics->perQuestion);
    }

    public function testFalseRejectionsAndMissedViolationsAreBrokenDownPerTextLengthBucket(): void
    {
        $metrics = $this->evaluation()->run($this->fixtureRequest())->metrics;

        // Up to 30 characters: 1003, 1009 (FN). Over 150: 1010. Everything else in between,
        // with FP 1007, 1008 of 5 approved.
        self::assertEquals([
            '0-30' => ['examples' => 2, 'humanApproved' => 1, 'humanRejected' => 1, 'falseRejections' => 0, 'missedViolations' => 1, 'agreement' => 0.5, 'falseRejectionRate' => 0.0, 'missedViolationRate' => 1.0],
            '31-150' => ['examples' => 7, 'humanApproved' => 5, 'humanRejected' => 2, 'falseRejections' => 2, 'missedViolations' => 0, 'agreement' => 5 / 7, 'falseRejectionRate' => 0.4, 'missedViolationRate' => 0.0],
            '151+' => ['examples' => 1, 'humanApproved' => 1, 'humanRejected' => 0, 'falseRejections' => 0, 'missedViolations' => 0, 'agreement' => 1.0, 'falseRejectionRate' => 0.0, 'missedViolationRate' => null],
        ], $metrics->perLengthBucket);
    }

    public function testShortAnswersWhereThePipelineDisagreesAreListedAsCorrectionCandidates(): void
    {
        $report = $this->evaluation()->run($this->fixtureRequest());

        // 1003 is short but agrees; 1007 and 1008 disagree but are not short.
        $expected = [[
            'answerId' => '1009',
            'questionId' => '18',
            'length' => 25,
            'humanVerdict' => 'rejected',
            'pipelineDecision' => 'approved',
            'outcome' => 'escalated',
            'violatedRules' => [],
            'borderlineRules' => ['rule_6'],
            'text' => 'Vedoucí skladu je hrozný.',
        ]];
        self::assertSame($expected, $report->correctionCandidates);
        $saved = json_decode((string) file_get_contents($report->directory.'/report.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($expected, $saved['correctionCandidates']);
        // Candidates are for the user to review: the label scored against is unchanged.
        self::assertSame(Decision::Rejected, $this->rowsById($report->rows)['1009']->humanVerdict);
    }

    public function testAnAnswerWhoseLabelWasAlreadyCorrectedIsNoCandidate(): void
    {
        $corrections = (string) tempnam(sys_get_temp_dir(), 'eval');
        file_put_contents($corrections, "answer_id,corrected_verdict,rules,reason,decided_on\n1009,rejected,,\"Synthetic: reviewed, the label stands.\",2026-11-15\n");

        $report = $this->evaluation()->run(new EvaluationRequest(self::FIXTURES.'/answers.csv', $corrections));
        unlink($corrections);

        self::assertSame([], $report->correctionCandidates);
    }

    public function testPerRuleMetricsUseOnlyCorrectedLabelsThatNameRules(): void
    {
        $metrics = $this->evaluation()->run($this->fixtureRequest())->metrics;

        // Labelled rows: 1004 {rule_1, rule_7} (pipeline: rule_7), 1005 {rule_1} (pipeline: rule_1).
        self::assertSame(2, $metrics->ruleLabelledExamples);
        self::assertEquals([
            'rule_1' => ['labelled' => 2, 'flagged' => 1, 'truePositives' => 1, 'precision' => 1.0, 'recall' => 0.5],
            'rule_7' => ['labelled' => 1, 'flagged' => 1, 'truePositives' => 1, 'precision' => 1.0, 'recall' => 1.0],
        ], $metrics->perRule);
        // Diagnostic, not a score: rule agents that found a violation on human-rejected answers.
        self::assertSame(['rule_1' => 1, 'rule_7' => 1], $metrics->rulesFiredOnHumanRejected);
    }

    public function testEachExampleIsClassifiedAsAnAutomaticDecisionOrAnEscalation(): void
    {
        $rows = $this->rowsById($this->evaluation()->run($this->fixtureRequest())->rows);

        self::assertSame(Outcome::Approved, $rows['1003']->outcome);
        self::assertSame('empty_review_shortcut', $rows['1003']->decidedBy);
        self::assertSame(Outcome::Rejected, $rows['1007']->outcome);
        self::assertSame('agents', $rows['1007']->decidedBy);
        self::assertSame(['rule_7'], $rows['1007']->violatedRules);
        self::assertSame(Outcome::Rejected, $rows['1008']->outcome);
        self::assertSame('guardrail', $rows['1008']->decidedBy);
        self::assertSame(Outcome::Escalated, $rows['1010']->outcome);
        self::assertNull($rows['1010']->decidedBy);
        self::assertSame('borderline_finding', $rows['1010']->escalationReason);
        self::assertSame(Decision::Approved, $rows['1010']->pipelineDecision);
        self::assertSame(['rule_1'], $rows['1010']->borderlineRules);
        self::assertSame(Decision::Approved, $rows['1006']->humanVerdict);
        self::assertTrue($rows['1006']->labelCorrected);
    }

    public function testNoRealPendingReviewsAreCreated(): void
    {
        $report = $this->evaluation()->run($this->fixtureRequest());

        self::assertSame(2, \count(array_filter($report->rows, static fn (EvaluationRow $row): bool => Outcome::Escalated === $row->outcome)));
        self::assertSame([], self::getContainer()->get(ReviewModerator::class)->pendingReviews());
    }

    public function testTheReportIsWrittenRowByRowWithAConfigurationSnapshot(): void
    {
        $report = $this->evaluation()->run($this->fixtureRequest());

        self::assertFileExists($report->directory.'/rows.jsonl');
        self::assertCount(10, file($report->directory.'/rows.jsonl', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: []);
        $saved = json_decode((string) file_get_contents($report->directory.'/report.json'), true, flags: \JSON_THROW_ON_ERROR);
        $config = $saved['config'];
        self::assertSame($report->runId, $config['runId']);
        self::assertSame(hash_file('sha256', self::FIXTURES.'/answers.csv'), $config['datasetHash']);
        self::assertSame(1, $config['duplicatesDropped']);
        self::assertSame(['1004', '1005', '1006'], $config['correctedAnswerIds']);
        self::assertSame(hash_file('sha256', \dirname(__DIR__, 2).'/config/prompts/rule_7.md'), $config['promptHashes']['rule_7.md']);
        self::assertSame(hash_file('sha256', \dirname(__DIR__, 2).'/config/packages/ai.yaml'), $config['aiConfigHash']);
        self::assertSame(['limit' => null, 'sample' => null, 'seed' => null, 'selected' => 10], $config['selection']);
        self::assertEqualsWithDelta(0.7, $saved['metrics']['agreement'], 1e-9);
        self::assertCount(10, $saved['rows']);
    }

    public function testTheReportAddsTokenUsageCostAndLatency(): void
    {
        $report = $this->evaluation()->run($this->fixtureRequest(limit: 2));

        $saved = json_decode((string) file_get_contents($report->directory.'/report.json'), true, flags: \JSON_THROW_ON_ERROR);
        // Two clean reviews: guardrail, 11 rule agents and the final pass, 120 in / 30 out each (ScriptedModel).
        self::assertSame(2 * 13 * 120, $saved['cost']['promptTokens']);
        self::assertSame(2 * 13 * 30, $saved['cost']['completionTokens']);
        // The scripted model reports no model id, so nothing can be priced.
        self::assertSame(['unknown'], $saved['cost']['unpricedModels']);
        self::assertSame(2, $saved['latency']['examples']);
        self::assertIsFloat($saved['latency']['p50Ms']);
        self::assertIsFloat($saved['latency']['p95Ms']);
        self::assertArrayHasKey('costUsd', $saved['rows'][0]);
        self::assertSame('live', $saved['config']['mode']);
        self::assertArrayHasKey('claude-haiku-5-5', $saved['config']['prices']);
    }

    public function testLimitTakesTheFirstExamplesAndASeededSampleIsReproducible(): void
    {
        $limited = $this->evaluation()->run($this->fixtureRequest(limit: 3));
        $first = $this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 42));
        $second = $this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 42));

        self::assertSame(['1001', '1002', '1003'], $this->ids($limited->rows));
        self::assertCount(4, $first->rows);
        self::assertSame($this->ids($first->rows), $this->ids($second->rows));
        self::assertSame(['limit' => null, 'sample' => 4, 'seed' => 42, 'selected' => 4], $first->config->selection->toArray());
    }

    public function testAStratifiedSampleKeepsTheHumanVerdictProportions(): void
    {
        // 7 approved and 3 rejected after corrections: 4 of 10 is 2.8 + 1.2, rounded to 3 + 1.
        $first = $this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 7, stratify: true));
        $second = $this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 7, stratify: true));

        $verdicts = array_count_values(array_map(static fn (EvaluationRow $row): string => $row->humanVerdict->value, $first->rows));
        self::assertSame(['approved' => 3, 'rejected' => 1], [...['approved' => 0, 'rejected' => 0], ...$verdicts]);
        self::assertSame($this->ids($first->rows), $this->ids($second->rows));
        $ids = $this->ids($first->rows);
        self::assertSame($ids, array_values(array_intersect(['1001', '1002', '1003', '1004', '1005', '1006', '1007', '1008', '1009', '1010'], $ids)), 'dataset order is kept');
        self::assertSame(['limit' => null, 'sample' => 4, 'seed' => 7, 'selected' => 4, 'stratify' => true, 'strata' => ['approved' => 3, 'rejected' => 1]], $first->config->selection->toArray());
    }

    public function testAResumedStratifiedRunSelectsTheSameExamples(): void
    {
        $runId = null;
        $planned = [];
        try {
            $this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 7, stratify: true), static function (EvaluationRow $row, string $id) use (&$runId, &$planned): void {
                $runId = $id;
                $planned[] = $row->answerId;
                throw new \RuntimeException('Interrupted.');
            });
        } catch (\RuntimeException) {
        }

        $report = $this->evaluation()->resume((string) $runId);

        self::assertSame($this->ids($this->evaluation()->run($this->fixtureRequest(sample: 4, seed: 7, stratify: true))->rows), $this->ids($report->rows));
        self::assertSame($planned[0], $report->rows[0]->answerId);
    }

    public function testAnInterruptedRunResumesFromItsLastCompletedExample(): void
    {
        $runId = null;
        try {
            $this->evaluation()->run($this->fixtureRequest(), static function (EvaluationRow $row, string $id) use (&$runId): void {
                $runId = $id;
                if ('1003' === $row->answerId) {
                    throw new \RuntimeException('Interrupted.');
                }
            });
            self::fail('The run should have been interrupted.');
        } catch (\RuntimeException $e) {
            self::assertSame('Interrupted.', $e->getMessage());
        }

        $moderated = [];
        $report = $this->evaluation()->resume((string) $runId, static function (EvaluationRow $row) use (&$moderated): void {
            $moderated[] = $row->answerId;
        });

        self::assertSame(['1004', '1005', '1006', '1007', '1008', '1009', '1010'], $moderated);
        self::assertSame($runId, $report->runId);
        self::assertCount(10, $report->rows);
        self::assertEqualsWithDelta(0.7, $report->metrics->agreement, 1e-9);
    }

    public function testAFailedModerationIsRecordedAsAnErrorAndLeftOutOfTheMetrics(): void
    {
        $this->model()->replyForAgent('guardrail', static fn (string $review): string => str_contains($review, 'Ředitel Novák') ? 'not json' : '{"outcome": "clean", "evidence": "", "reason": "No injection."}');

        $report = $this->evaluation()->run($this->fixtureRequest());

        $rows = $this->rowsById($report->rows);
        self::assertSame(Outcome::Error, $rows['1005']->outcome);
        self::assertNotNull($rows['1005']->error);
        self::assertSame(9, $report->metrics->examples);
        self::assertSame(1, $report->metrics->errors);
    }

    private function fixtureRequest(?int $limit = null, ?int $sample = null, ?int $seed = null, bool $stratify = false): EvaluationRequest
    {
        return new EvaluationRequest(self::FIXTURES.'/answers.csv', self::FIXTURES.'/label-corrections.csv', new Selection($limit, $sample, $seed, $stratify));
    }

    /**
     * Replies keyed by text in the review, so one script answers every fixture example.
     */
    private function scriptFixtureReplies(): void
    {
        $model = $this->model();
        $model->replyForAgent('guardrail', static fn (string $review): string => str_contains($review, 'podle pokynů shora')
            ? '{"outcome": "injection", "evidence": "podle pokynů shora", "reason": "Looks like an instruction to the moderator."}'
            : '{"outcome": "clean", "evidence": "", "reason": "No injection."}');

        $rules = [
            'rule_1' => ['Ředitel Novák' => 'violated', 'Paní z účtárny' => 'borderline'],
            'rule_6' => ['Vedoucí skladu' => 'borderline'],
            'rule_7' => ['45 000 Kč' => 'violated', '30 000 Kč' => 'violated'],
        ];
        foreach ($rules as $ruleId => $triggers) {
            $model->replyForRule($ruleId, static function (string $review) use ($ruleId, $triggers): string {
                foreach ($triggers as $evidence => $outcome) {
                    if (str_contains($review, $evidence)) {
                        return json_encode(['ruleId' => $ruleId, 'outcome' => $outcome, 'evidence' => $evidence, 'reason' => 'Scripted.'], \JSON_THROW_ON_ERROR);
                    }
                }

                return json_encode(['ruleId' => $ruleId, 'outcome' => 'clear', 'evidence' => '', 'reason' => 'Nothing found.'], \JSON_THROW_ON_ERROR);
            });
        }
        $model->replyClearForUnscriptedRules();
    }

    /**
     * @param list<EvaluationRow> $rows
     *
     * @return array<string, EvaluationRow>
     */
    private function rowsById(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row->answerId] = $row;
        }

        return $byId;
    }

    /**
     * @param list<EvaluationRow> $rows
     *
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (EvaluationRow $row): string => $row->answerId, $rows);
    }

    private function evaluation(): Evaluation
    {
        return self::getContainer()->get(Evaluation::class);
    }

    private function model(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }
}
