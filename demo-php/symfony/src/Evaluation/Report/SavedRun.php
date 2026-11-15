<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Evaluation\Enum\Disagreement;

/**
 * One saved evaluation run as the web pages read it: the configuration snapshot and, once the run
 * has finished, its report.json as decoded JSON.
 *
 * The report stays an array on purpose: later tickets add keys to report.json, and the page shows
 * what a run holds instead of failing on keys this class doesn't know.
 */
final readonly class SavedRun
{
    /** The report.json keys written by the evaluation core (ticket 08). */
    public const array CORE_REPORT_KEYS = ['config', 'models', 'metrics', 'rows'];

    /** The metrics written by the evaluation core (EvaluationMetrics), each with its own place on the page. */
    public const array CORE_METRICS = [
        'examples', 'errors', 'agreement', 'rejectionPrecision', 'rejectionRecall', 'rejectionF1',
        'falseRejectionRate', 'missedViolationRate', 'confusionMatrix', 'escalationRate',
        'automaticDecisions', 'automaticAccuracy', 'guardrailFalsePositives', 'ruleLabelledExamples',
        'perRule', 'rulesFiredOnHumanRejected',
    ];

    /**
     * Sections later tickets add to report.json (09: cost and latency; 11: breakdowns and
     * correction candidates), by the keys that may hold them. A run without them says so.
     */
    public const array OPTIONAL_SECTIONS = [
        'cost' => ['cost', 'latency'],
        'breakdowns' => ['perQuestion', 'perLengthBucket', 'perLength'],
        'correctionCandidates' => ['correctionCandidates'],
    ];

    /**
     * @param array<string, mixed>  $config      the configuration snapshot (config.json)
     * @param ?array<string, mixed> $report      report.json, or null while the run hasn't finished
     * @param int                   $rowsWritten finished examples in rows.jsonl
     */
    public function __construct(
        public string $id,
        public array $config,
        public ?array $report,
        public int $rowsWritten,
    ) {
    }

    public function isFinished(): bool
    {
        return null !== $this->report;
    }

    public function startedAt(): ?\DateTimeImmutable
    {
        $startedAt = $this->config['startedAt'] ?? null;
        if (!\is_string($startedAt)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat(\DATE_ATOM, $startedAt) ?: null;
    }

    /**
     * @return array<string, mixed>
     */
    public function metrics(): array
    {
        $metrics = $this->report['metrics'] ?? [];

        /** @var array<string, mixed> */
        return \is_array($metrics) ? $metrics : [];
    }

    /**
     * @return array<string, list<string>> model ids the provider reported, by stage
     */
    public function models(): array
    {
        $models = $this->report['models'] ?? [];

        /** @var array<string, list<string>> */
        return \is_array($models) ? $models : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = $this->report['rows'] ?? [];

        /** @var list<array<string, mixed>> */
        return \is_array($rows) ? array_values(array_filter($rows, \is_array(...))) : [];
    }

    /**
     * @return ?array<string, mixed>
     */
    public function row(string $answerId): ?array
    {
        foreach ($this->rows() as $row) {
            $id = $row['answerId'] ?? null;
            if (\is_scalar($id) && $answerId === (string) $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Scored examples whose pipeline decision (provisional for an escalation) differs from the
     * human verdict, in dataset order, optionally only one kind.
     *
     * @return list<array<string, mixed>>
     */
    public function disagreements(?Disagreement $kind = null): array
    {
        return array_values(array_filter($this->rows(), static function (array $row) use ($kind): bool {
            $rowKind = Disagreement::of($row);

            return null !== $rowKind && (null === $kind || $kind === $rowKind);
        }));
    }

    /**
     * An optional section of the report (see OPTIONAL_SECTIONS), by key, looked up in the metrics
     * first and then at the top level of report.json. Empty when the run doesn't have it; a key
     * that is present but empty (nothing to report) is kept.
     *
     * @return array<string, mixed>
     */
    public function optionalSection(string $section): array
    {
        $found = [];
        foreach (self::OPTIONAL_SECTIONS[$section] ?? [] as $key) {
            $value = $this->metrics()[$key] ?? $this->report[$key] ?? null;
            if (null !== $value) {
                $found[$key] = $value;
            }
        }

        return $found;
    }

    /**
     * Report data the page has no section for: metrics and top-level keys that are neither the
     * evaluation core's nor an optional section's. Drawn generically, so nothing a later ticket
     * adds is hidden.
     *
     * @return array<string, mixed>
     */
    public function otherData(): array
    {
        $known = array_flip([...self::CORE_METRICS, ...array_merge(...array_values(self::OPTIONAL_SECTIONS))]);
        $other = array_diff_key($this->metrics(), $known);
        foreach (array_diff_key($this->report ?? [], array_flip(self::CORE_REPORT_KEYS), $known) as $key => $value) {
            $other[$key] = $value;
        }

        return $other;
    }
}
