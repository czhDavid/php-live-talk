<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * Trace decisions (TraceEntry::$decision) that no stage output enum covers. The others are the
 * values of RuleOutcome, Guardrail\GuardrailOutcome, FinalPassAgreement and Decision.
 */
enum StageDecision: string
{
    /** The empty-review shortcut matched: the review states no opinion. */
    case Empty = 'empty';
    /** The empty-review shortcut didn't match. */
    case NotEmpty = 'not_empty';
    /** The run is paused for a human moderator. */
    case Waiting = 'waiting';
    /** The stage didn't run (e.g. the final pass after a suspicious guardrail result). */
    case Skipped = 'skipped';
}
