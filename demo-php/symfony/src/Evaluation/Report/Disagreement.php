<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Evaluation\Outcome;
use App\Moderation\Decision;
use App\Moderation\EscalationReason;

/**
 * How a report row disagrees with the human verdict. An escalated row counts with its provisional
 * decision, as in the metrics; a suspicious escalation has none, so it never disagrees.
 */
enum Disagreement: string
{
    /** Approved by the human, rejected by the pipeline. */
    case FalseRejection = 'false_rejection';
    /** Rejected by the human, approved by the pipeline. */
    case MissedViolation = 'missed_violation';

    /**
     * @param array<string, mixed> $row a report row
     */
    public static function of(array $row): ?self
    {
        if (Outcome::Error->value === ($row['outcome'] ?? null) || EscalationReason::GuardrailSuspicious->value === ($row['escalationReason'] ?? null)) {
            return null;
        }

        return match ([$row['humanVerdict'] ?? null, $row['pipelineDecision'] ?? null]) {
            [Decision::Approved->value, Decision::Rejected->value] => self::FalseRejection,
            [Decision::Rejected->value, Decision::Approved->value] => self::MissedViolation,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::FalseRejection => 'False rejection',
            self::MissedViolation => 'Missed violation',
        };
    }
}
