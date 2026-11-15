<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * What ReviewModerator::moderate() returns: a Verdict, or EscalationRequired when the review
 * needs a human look. Ticket 05 turns the escalation into a real pending review.
 */
interface ModerationOutcome
{
    /** @var list<TraceEntry> the moderation trace up to this outcome */
    public array $trace { get; }
}
