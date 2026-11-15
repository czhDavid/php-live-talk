<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Enum\Outcome;
use App\Moderation\Enum\EscalationReason;

/**
 * Two run reports side by side: the examples whose outcome changed (for example after a prompt
 * change) and the deltas of the headline metrics, cost and latency. It reads `report.json` as
 * plain data, so reports written before a metric existed still compare (the metric is null).
 *
 * Fills a Symfony AI gap: Symfony AI has no evaluation runs to compare.
 */
final readonly class RunComparison
{
    /** Headline metrics compared, all ratios except the counts. */
    public const array METRICS = ['examples', 'errors', 'agreement', 'rejectionPrecision', 'rejectionRecall', 'rejectionF1', 'falseRejectionRate', 'missedViolationRate', 'escalationRate', 'automaticAccuracy', 'guardrailFalsePositives'];

    /**
     * @param list<array{answerId: string, humanVerdict: string, base: string, candidate: string, baseAgrees: bool, candidateAgrees: bool, text: string}> $changed         in base order; an outcome is "approved", "rejected", "error" or "escalated (<provisional decision>)"
     * @param list<string>                                                                                                                                $onlyInBase      answer ids
     * @param list<string>                                                                                                                                $onlyInCandidate answer ids
     * @param array<string, array{base: int|float|null, candidate: int|float|null, delta: int|float|null}>                                                $deltas          metric, cost and latency name => values; delta = candidate - base
     */
    public function __construct(
        public string $baseRunId,
        public string $candidateRunId,
        public int $compared,
        public array $changed,
        public array $onlyInBase,
        public array $onlyInCandidate,
        public array $deltas,
    ) {
    }

    /**
     * @param array<string, mixed> $base      a decoded report.json
     * @param array<string, mixed> $candidate a decoded report.json
     */
    public static function of(array $base, array $candidate): self
    {
        $baseRows = self::rowsById($base);
        $candidateRows = self::rowsById($candidate);

        $changed = [];
        foreach (array_intersect_key($baseRows, $candidateRows) as $id => $before) {
            $after = $candidateRows[$id];
            if (self::outcome($before) !== self::outcome($after)) {
                $changed[] = [
                    'answerId' => (string) $id,
                    'humanVerdict' => self::string($before, 'humanVerdict'),
                    'base' => self::outcome($before),
                    'candidate' => self::outcome($after),
                    'baseAgrees' => self::agrees($before),
                    'candidateAgrees' => self::agrees($after),
                    'text' => self::string($before, 'text'),
                ];
            }
        }

        $deltas = [];
        foreach (self::METRICS as $metric) {
            $deltas[$metric] = self::delta(self::number($base, 'metrics', $metric), self::number($candidate, 'metrics', $metric));
        }
        foreach (['cost' => ['totalTokens', 'estimatedCostUsd', 'costPerExampleUsd'], 'latency' => ['p50Ms', 'p95Ms']] as $section => $keys) {
            foreach ($keys as $key) {
                $deltas[$section.'.'.$key] = self::delta(self::number($base, $section, $key), self::number($candidate, $section, $key));
            }
        }

        return new self(
            baseRunId: self::string(\is_array($base['config'] ?? null) ? $base['config'] : [], 'runId'),
            candidateRunId: self::string(\is_array($candidate['config'] ?? null) ? $candidate['config'] : [], 'runId'),
            compared: \count(array_intersect_key($baseRows, $candidateRows)),
            changed: $changed,
            onlyInBase: array_map(strval(...), array_keys(array_diff_key($baseRows, $candidateRows))),
            onlyInCandidate: array_map(strval(...), array_keys(array_diff_key($candidateRows, $baseRows))),
            deltas: $deltas,
        );
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, array<mixed>>
     */
    private static function rowsById(array $report): array
    {
        $rows = [];
        foreach (\is_array($report['rows'] ?? null) ? $report['rows'] : [] as $row) {
            if (\is_array($row) && isset($row['answerId'])) {
                $rows[self::string($row, 'answerId')] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<mixed> $row
     */
    private static function outcome(array $row): string
    {
        $outcome = self::string($row, 'outcome');

        return Outcome::Escalated->value === $outcome ? \sprintf('escalated (%s)', self::provisional($row) ?? 'no provisional decision') : $outcome;
    }

    /**
     * @param array<mixed> $row
     */
    private static function agrees(array $row): bool
    {
        $decision = self::provisional($row);

        return null !== $decision && $decision === ($row['humanVerdict'] ?? null);
    }

    /**
     * The row's pipeline decision; none for a suspicious escalation (older reports recorded "rejected").
     *
     * @param array<mixed> $row
     */
    private static function provisional(array $row): ?string
    {
        $decision = self::string($row, 'pipelineDecision');

        return '' === $decision || EscalationReason::GuardrailSuspicious->value === ($row['escalationReason'] ?? null) ? null : $decision;
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        return \is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function number(array $report, string $section, string $key): int|float|null
    {
        $value = \is_array($report[$section] ?? null) ? ($report[$section][$key] ?? null) : null;

        return \is_int($value) || \is_float($value) ? $value : null;
    }

    /**
     * @return array{base: int|float|null, candidate: int|float|null, delta: int|float|null}
     */
    private static function delta(int|float|null $base, int|float|null $candidate): array
    {
        return ['base' => $base, 'candidate' => $candidate, 'delta' => null === $base || null === $candidate ? null : $candidate - $base];
    }
}
