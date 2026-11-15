<?php

declare(strict_types=1);

namespace App\Evaluation\Cost;

use App\Evaluation\Enum\Outcome;
use App\Evaluation\EvaluationRow;

/**
 * Per-review latency of a run (the whole pipeline for one review), over the rows that did not
 * fail. Percentiles use the nearest-rank method: p is the value at rank ceil(p/100 * n).
 * In a replay run this measures the replay, not the model.
 *
 * Fills a Symfony AI gap: Symfony AI traces durations but doesn't aggregate them.
 */
final readonly class RunLatency
{
    public function __construct(
        public int $examples,
        public ?float $p50Ms,
        public ?float $p95Ms,
        public ?float $meanMs,
        public ?float $maxMs,
    ) {
    }

    /**
     * @param list<EvaluationRow> $rows
     */
    public static function fromRows(array $rows): self
    {
        $durations = array_map(
            static fn (EvaluationRow $row): float => $row->durationMs,
            array_values(array_filter($rows, static fn (EvaluationRow $row): bool => Outcome::Error !== $row->outcome)),
        );
        sort($durations);
        $count = \count($durations);

        return new self(
            examples: $count,
            p50Ms: self::percentile($durations, 50),
            p95Ms: self::percentile($durations, 95),
            meanMs: 0 === $count ? null : array_sum($durations) / $count,
            maxMs: 0 === $count ? null : $durations[$count - 1],
        );
    }

    /**
     * @param list<float> $sorted
     */
    private static function percentile(array $sorted, int $percent): ?float
    {
        if ([] === $sorted) {
            return null;
        }

        return $sorted[max(0, (int) ceil($percent / 100 * \count($sorted)) - 1)];
    }
}
