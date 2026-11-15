<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Moderation\BorderlineResolution;
use App\Moderation\DecidedBy;
use App\Moderation\Decision;
use App\Moderation\TraceEntry;

/**
 * An automatic verdict from a report row, shaped like a Verdict for the moderation timeline.
 */
final readonly class ReportedVerdict
{
    /**
     * @param list<array{ruleId: string, evidence: string, reason: string}>                                   $violations
     * @param list<array{ruleId: string, evidence: string, reason: string, resolution: BorderlineResolution}> $borderline
     * @param list<TraceEntry>                                                                                $trace
     */
    public function __construct(
        public Decision $decision,
        public DecidedBy $decidedBy,
        public array $violations,
        public array $borderline,
        public array $trace,
    ) {
    }
}
