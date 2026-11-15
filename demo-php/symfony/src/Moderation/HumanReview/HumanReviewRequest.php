<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\EscalationReason;

/**
 * The trace output of the pause: why a human is needed and what the final pass asked them
 * (the arguments of its unanswered `ask_human` tool call).
 */
final readonly class HumanReviewRequest
{
    public function __construct(
        public EscalationReason $reason,
        public string $question,
    ) {
    }
}
