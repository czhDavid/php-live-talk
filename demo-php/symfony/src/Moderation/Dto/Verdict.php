<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\DecidedBy;
use App\Moderation\Enum\Decision;

final readonly class Verdict implements ModerationOutcome
{
    /**
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline
     * @param list<TraceEntry>     $trace
     */
    public function __construct(
        public Decision $decision,
        public array $violations,
        public array $borderline,
        public DecidedBy $decidedBy,
        public array $trace,
    ) {
    }
}
