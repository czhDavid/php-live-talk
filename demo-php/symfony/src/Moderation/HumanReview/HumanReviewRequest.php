<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\Enum\EscalationReason;
use App\Moderation\Enum\PausedBy;

/**
 * The trace output of the pause: why a human is needed, what they are asked (the arguments of
 * the unanswered `ask_human` tool call), and who made that call.
 */
final readonly class HumanReviewRequest
{
    public function __construct(
        public EscalationReason $reason,
        public string $question,
        public PausedBy $pausedBy,
    ) {
    }
}
