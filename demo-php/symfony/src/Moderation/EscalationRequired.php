<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * The review needs a human decision. Nothing is saved yet; ticket 05 turns this into a pending review.
 */
final readonly class EscalationRequired implements ModerationOutcome
{
    /**
     * @param Decision             $provisionalDecision what the rule findings alone would decide
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline
     * @param list<TraceEntry>     $trace
     */
    public function __construct(
        public EscalationReason $reason,
        public Decision $provisionalDecision,
        public array $violations,
        public array $borderline,
        public array $trace,
    ) {
    }
}
