<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Moderation\DecidedBy;
use App\Moderation\Decision;

/**
 * Agreement of the pipeline with the (corrected) human labels.
 *
 * Fills a Symfony AI gap: Symfony AI has no scorer or metrics.
 *
 * Errors are left out. An escalated example counts with its provisional decision (what the
 * agents alone would have decided), so escalating can't hide a wrong call; `automaticAccuracy`
 * scores the automatic decisions alone. Rejection is the positive class. A rate is null when
 * its denominator is zero.
 */
final readonly class EvaluationMetrics
{
    /**
     * @param array<string, array<string, int>>                                                                        $confusionMatrix           human verdict => pipeline outcome (approved / rejected / escalated) => count
     * @param array<string, array{labelled: int, flagged: int, truePositives: int, precision: ?float, recall: ?float}> $perRule                   only over examples whose corrected label names rules
     * @param array<string, int>                                                                                       $rulesFiredOnHumanRejected rule => human-rejected examples it found violated; a diagnostic, not a score
     */
    public function __construct(
        public int $examples,
        public int $errors,
        public ?float $agreement,
        public ?float $rejectionPrecision,
        public ?float $rejectionRecall,
        public ?float $rejectionF1,
        public ?float $falseRejectionRate,
        public ?float $missedViolationRate,
        public array $confusionMatrix,
        public ?float $escalationRate,
        public int $automaticDecisions,
        public ?float $automaticAccuracy,
        public int $guardrailFalsePositives,
        public int $ruleLabelledExamples,
        public array $perRule,
        public array $rulesFiredOnHumanRejected,
    ) {
    }

    /**
     * @param list<EvaluationRow> $rows
     */
    public static function fromRows(array $rows): self
    {
        $scored = array_values(array_filter($rows, static fn (EvaluationRow $row): bool => Outcome::Error !== $row->outcome));
        $count = static fn (callable $filter): int => \count(array_filter($scored, $filter));

        $truePositives = $count(static fn (EvaluationRow $r): bool => Decision::Rejected === $r->humanVerdict && Decision::Rejected === $r->pipelineDecision);
        $falsePositives = $count(static fn (EvaluationRow $r): bool => Decision::Approved === $r->humanVerdict && Decision::Rejected === $r->pipelineDecision);
        $falseNegatives = $count(static fn (EvaluationRow $r): bool => Decision::Rejected === $r->humanVerdict && Decision::Approved === $r->pipelineDecision);
        $humanApproved = $count(static fn (EvaluationRow $r): bool => Decision::Approved === $r->humanVerdict);
        $humanRejected = \count($scored) - $humanApproved;
        $automatic = array_filter($scored, static fn (EvaluationRow $r): bool => $r->isAutomatic());

        $confusion = [];
        foreach (Decision::cases() as $human) {
            foreach ([Outcome::Approved, Outcome::Rejected, Outcome::Escalated] as $outcome) {
                $confusion[$human->value][$outcome->value] = $count(static fn (EvaluationRow $r): bool => $human === $r->humanVerdict && $outcome === $r->outcome);
            }
        }

        $rulesFired = [];
        foreach ($scored as $row) {
            if (Decision::Rejected === $row->humanVerdict) {
                foreach ($row->violatedRules as $rule) {
                    $rulesFired[$rule] = ($rulesFired[$rule] ?? 0) + 1;
                }
            }
        }
        uksort($rulesFired, strnatcmp(...));

        $labelled = array_values(array_filter($scored, static fn (EvaluationRow $r): bool => [] !== $r->labelRules));

        return new self(
            examples: \count($scored),
            errors: \count($rows) - \count($scored),
            agreement: self::ratio($count(static fn (EvaluationRow $r): bool => $r->agrees()), \count($scored)),
            rejectionPrecision: self::ratio($truePositives, $truePositives + $falsePositives),
            rejectionRecall: self::ratio($truePositives, $truePositives + $falseNegatives),
            rejectionF1: self::ratio(2 * $truePositives, 2 * $truePositives + $falsePositives + $falseNegatives),
            falseRejectionRate: self::ratio($falsePositives, $humanApproved),
            missedViolationRate: self::ratio($falseNegatives, $humanRejected),
            confusionMatrix: $confusion,
            escalationRate: self::ratio($count(static fn (EvaluationRow $r): bool => Outcome::Escalated === $r->outcome), \count($scored)),
            automaticDecisions: \count($automatic),
            automaticAccuracy: self::ratio(\count(array_filter($automatic, static fn (EvaluationRow $r): bool => $r->agrees())), \count($automatic)),
            guardrailFalsePositives: $count(static fn (EvaluationRow $r): bool => Decision::Approved === $r->humanVerdict && Outcome::Rejected === $r->outcome && DecidedBy::Guardrail->value === $r->decidedBy),
            ruleLabelledExamples: \count($labelled),
            perRule: self::perRule($labelled),
            rulesFiredOnHumanRejected: $rulesFired,
        );
    }

    /**
     * A rule counts as flagged when its agent found it violated.
     *
     * @param list<EvaluationRow> $labelled
     *
     * @return array<string, array{labelled: int, flagged: int, truePositives: int, precision: ?float, recall: ?float}>
     */
    private static function perRule(array $labelled): array
    {
        $rules = [];
        foreach ($labelled as $row) {
            foreach ([...$row->labelRules, ...$row->violatedRules] as $rule) {
                $rules[$rule] = true;
            }
        }
        $rules = array_keys($rules);
        natsort($rules);

        $perRule = [];
        foreach ($rules as $rule) {
            $isLabelled = static fn (EvaluationRow $r): bool => \in_array($rule, $r->labelRules, true);
            $isFlagged = static fn (EvaluationRow $r): bool => \in_array($rule, $r->violatedRules, true);
            $labelledCount = \count(array_filter($labelled, $isLabelled));
            $flagged = \count(array_filter($labelled, $isFlagged));
            $truePositives = \count(array_filter($labelled, static fn (EvaluationRow $r): bool => $isLabelled($r) && $isFlagged($r)));
            $perRule[$rule] = [
                'labelled' => $labelledCount,
                'flagged' => $flagged,
                'truePositives' => $truePositives,
                'precision' => self::ratio($truePositives, $flagged),
                'recall' => self::ratio($truePositives, $labelledCount),
            ];
        }

        return $perRule;
    }

    private static function ratio(int $numerator, int $denominator): ?float
    {
        return 0 === $denominator ? null : $numerator / $denominator;
    }
}
