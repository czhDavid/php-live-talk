<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Moderation\Decision;
use App\Moderation\EscalationReason;
use App\Moderation\TraceEntry;

/**
 * An escalated example from a report row, shaped like a PendingReview for the moderation timeline
 * (without an id: an evaluation run has nothing to resolve).
 */
final readonly class ReportedEscalation
{
    /**
     * @param list<array{ruleId: string, evidence: string, reason: string}> $violations
     * @param list<array{ruleId: string, evidence: string, reason: string}> $borderline
     * @param list<TraceEntry>                                              $trace
     */
    public function __construct(
        public Decision $provisionalDecision,
        public EscalationReason $reason,
        public array $violations,
        public array $borderline,
        public array $trace,
    ) {
    }
}
