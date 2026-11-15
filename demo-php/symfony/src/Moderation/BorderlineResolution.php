<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * How a borderline rule finding was resolved.
 */
enum BorderlineResolution: string
{
    /** Approved without a human look. Ticket 04 replaces this path with escalation to human review. */
    case NotReviewed = 'not_reviewed';
}
