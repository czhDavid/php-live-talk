<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * How a borderline rule finding was resolved.
 */
enum BorderlineResolution: string
{
    /** No human has decided it yet (an escalated review). Ticket 05 adds the human resolutions. */
    case NotReviewed = 'not_reviewed';
}
