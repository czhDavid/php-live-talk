<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\BorderlineRule;
use App\Moderation\Decision;
use App\Moderation\EscalationReason;
use App\Moderation\ModerationOutcome;
use App\Moderation\RuleViolation;
use App\Moderation\TraceEntry;

/**
 * A paused run waiting for a human moderator. Its message bag (ending in the unanswered
 * `ask_human` tool call) is in the `pending_reviews` message store under the same id;
 * this handle is what the pending index keeps for listing.
 */
final readonly class PendingReview implements ModerationOutcome
{
    /**
     * @param string               $id                  the paused message bag's id (RFC 4122 UUID)
     * @param Decision             $provisionalDecision what the agents alone would decide
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline          the rules a human decides one by one
     * @param string               $question            what the final pass asked the human moderator
     * @param list<TraceEntry>     $trace
     */
    public function __construct(
        public string $id,
        public string $review,
        public EscalationReason $reason,
        public Decision $provisionalDecision,
        public array $violations,
        public array $borderline,
        public string $question,
        public array $trace,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
