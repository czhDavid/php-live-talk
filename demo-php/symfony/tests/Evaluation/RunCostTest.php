<?php

declare(strict_types=1);

namespace App\Tests\Evaluation;

use App\Evaluation\Cost\ModelPrices;
use App\Evaluation\Cost\RunCost;
use App\Evaluation\Cost\RunLatency;
use App\Evaluation\Enum\Outcome;
use App\Evaluation\EvaluationRow;
use App\Moderation\Enum\Decision;
use PHPUnit\Framework\TestCase;

/**
 * Hand-calculated cost and latency of a run. Prices (USD per million tokens):
 * haiku 1 in / 5 out, sonnet 3 in / 15 out.
 *
 * | row | stage      | model                         | in     | out   | cost USD                  | duration |
 * | A   | guardrail  | eu.anthropic.claude-haiku-5-5 | 1 000  | 100   | 0.001 + 0.0005 = 0.0015   | 100 ms   |
 * | A   | final_pass | eu.anthropic.claude-sonnet-5-5| 2 000  | 200   | 0.006 + 0.003  = 0.009    |          |
 * | B   | guardrail  | eu.anthropic.claude-haiku-5-5 | 3 000  | 300   | 0.003 + 0.0015 = 0.0045   | 300 ms   |
 * | C   | guardrail  | some-other-model (unpriced)   | 500    | 50    | n/a                       | 200 ms   |
 * | D   | error      | -                             | 0      | 0     | 0                         | 400 ms   |
 * | E   | (no model) | -                             | -      | -     | -                         | 1000 ms  |
 *
 * Total priced cost 0.015 USD. Latency over the non-error rows A, B, C, E (100, 200, 300, 1000 ms),
 * nearest rank: p50 = 2nd = 200 ms, p95 = 4th = 1000 ms, mean 400 ms.
 */
final class RunCostTest extends TestCase
{
    private const string HAIKU = 'eu.anthropic.claude-haiku-5-5';
    private const string SONNET = 'eu.anthropic.claude-sonnet-5-5';

    public function testCostIsAggregatedPerModelFromConfiguredPrices(): void
    {
        $cost = RunCost::fromRows($this->rows(), $this->prices());

        self::assertSame(6500, $cost->promptTokens);
        self::assertSame(650, $cost->completionTokens);
        self::assertSame(7150, $cost->totalTokens);
        self::assertEqualsWithDelta(0.015, $cost->estimatedCostUsd, 1e-12);
        self::assertSame(['some-other-model'], $cost->unpricedModels);
        self::assertSame(2, $cost->perModel[self::HAIKU]['calls']);
        self::assertSame(4000, $cost->perModel[self::HAIKU]['promptTokens']);
        self::assertSame(400, $cost->perModel[self::HAIKU]['completionTokens']);
        self::assertEqualsWithDelta(0.006, $cost->perModel[self::HAIKU]['costUsd'], 1e-12);
        self::assertEqualsWithDelta(0.009, $cost->perModel[self::SONNET]['costUsd'], 1e-12);
        self::assertNull($cost->perModel['some-other-model']['costUsd']);
        // Five examples were attempted (the error row too): 0.015 / 5.
        self::assertEqualsWithDelta(0.003, $cost->costPerExampleUsd, 1e-12);
    }

    public function testTheCostOfOneReviewSumsItsStages(): void
    {
        $prices = $this->prices();

        self::assertEqualsWithDelta(0.0105, $prices->costOfTrace($this->rows()[0]->trace), 1e-12);
        self::assertNull($prices->costOfTrace($this->rows()[2]->trace));
        self::assertSame(0.0, $prices->costOfTrace([]));
    }

    public function testAPriceKeyMatchesAnyModelIdThatContainsIt(): void
    {
        $prices = $this->prices();

        self::assertSame(['input' => 1.0, 'output' => 5.0], $prices->priceFor('claude-haiku-5-5'));
        self::assertSame(['input' => 1.0, 'output' => 5.0], $prices->priceFor('eu.anthropic.claude-haiku-5-5-v1:0'));
        self::assertNull($prices->priceFor('claude-opus-5'));
        self::assertNull($prices->priceFor(null));
    }

    public function testLatencyPercentilesUseTheNearestRankOverScoredRows(): void
    {
        $latency = RunLatency::fromRows($this->rows());

        self::assertSame(4, $latency->examples);
        self::assertSame(200.0, $latency->p50Ms);
        self::assertSame(1000.0, $latency->p95Ms);
        self::assertSame(400.0, $latency->meanMs);
        self::assertSame(1000.0, $latency->maxMs);
    }

    public function testAnEmptyRunHasNoLatencyOrCost(): void
    {
        $latency = RunLatency::fromRows([]);
        $cost = RunCost::fromRows([], $this->prices());

        self::assertNull($latency->p50Ms);
        self::assertNull($latency->p95Ms);
        self::assertSame(0.0, $cost->estimatedCostUsd);
        self::assertNull($cost->costPerExampleUsd);
    }

    private function prices(): ModelPrices
    {
        return new ModelPrices([
            'claude-haiku-5-5' => ['input' => 1.0, 'output' => 5.0],
            'claude-sonnet-5-5' => ['input' => 3.0, 'output' => 15.0],
        ]);
    }

    /**
     * @return list<EvaluationRow>
     */
    private function rows(): array
    {
        return [
            $this->row('A', 100.0, [$this->stage('guardrail', self::HAIKU, 1000, 100), $this->stage('final_pass', self::SONNET, 2000, 200)]),
            $this->row('B', 300.0, [$this->stage('guardrail', self::HAIKU, 3000, 300)]),
            $this->row('C', 200.0, [$this->stage('guardrail', 'some-other-model', 500, 50)]),
            $this->row('D', 400.0, [], Outcome::Error),
            $this->row('E', 1000.0, [['stage' => 'empty_review_shortcut', 'model' => null, 'promptTokens' => null, 'completionTokens' => null]]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stage(string $stage, string $model, int $in, int $out): array
    {
        return ['stage' => $stage, 'model' => $model, 'promptTokens' => $in, 'completionTokens' => $out];
    }

    /**
     * @param list<array<string, mixed>> $trace
     */
    private function row(string $id, float $durationMs, array $trace, Outcome $outcome = Outcome::Approved): EvaluationRow
    {
        return new EvaluationRow(
            answerId: $id,
            reviewId: 'r',
            questionId: '17',
            text: 'text',
            answeredAt: '2026-01-01 00:00:00',
            humanVerdict: Decision::Approved,
            originalHumanVerdict: Decision::Approved,
            labelCorrected: false,
            labelRules: [],
            outcome: $outcome,
            pipelineDecision: Outcome::Error === $outcome ? null : Decision::Approved,
            decidedBy: null,
            escalationReason: null,
            violatedRules: [],
            borderlineRules: [],
            promptTokens: array_sum(array_map(static fn (array $s): int => (int) ($s['promptTokens'] ?? 0), $trace)),
            completionTokens: array_sum(array_map(static fn (array $s): int => (int) ($s['completionTokens'] ?? 0), $trace)),
            durationMs: $durationMs,
            trace: $trace,
            error: Outcome::Error === $outcome ? 'failed' : null,
        );
    }
}
