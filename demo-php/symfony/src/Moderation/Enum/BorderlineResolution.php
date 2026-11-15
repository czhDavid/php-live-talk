<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * How a borderline rule finding was resolved.
 */
enum BorderlineResolution: string
{
    /** No human has decided it yet (a pending review). */
    case NotReviewed = 'not_reviewed';
    /** A human marked this rule as violated. */
    case HumanViolated = 'violated_by_human';
    /** A human marked this rule as clear. */
    case HumanCleared = 'cleared_by_human';
    /** A human approved the whole review instead of deciding rule by rule. */
    case HumanApprovedReview = 'review_approved_by_human';
    /** A human rejected the whole review instead of deciding rule by rule. */
    case HumanRejectedReview = 'review_rejected_by_human';
}
