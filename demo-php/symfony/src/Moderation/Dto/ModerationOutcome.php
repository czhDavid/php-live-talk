<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\ReviewModerator;

/**
 * What ReviewModerator::moderate() returns: a Verdict, or a HumanReview\PendingReview when the
 * review waits for a human moderator.
 */
interface ModerationOutcome
{
    /** @var list<TraceEntry> the moderation trace up to this outcome */
    public array $trace { get; }
}
