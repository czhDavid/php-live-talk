<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

/**
 * A human moderator's decision on one borderline rule.
 */
enum HumanRuleDecision: string
{
    case Violated = 'violated';
    case Clear = 'clear';
}
