<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\BorderlineRule;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use App\Moderation\Enum\FinalPassAgreement;
use App\Moderation\Enum\GuardrailOutcome;
use App\Moderation\Enum\Stage;
use App\Moderation\FinalPassReview;
use App\Moderation\Guardrail\GuardrailFinding;
use App\Moderation\ModerationOutcome;
use App\Moderation\RuleViolation;
use App\Moderation\TraceEntry;

/**
 * A paused run waiting for a human moderator. Its message bag (ending in the unanswered
 * `ask_human` tool call) is in the `pending_reviews` message store under the same id;
 * this handle is what the pending index keeps for listing. A suspicious review (the guardrail
 * was unsure) has no message bag: no policy agent saw it, so there is no agent run to resume.
 */
final readonly class PendingReview implements ModerationOutcome
{
    /**
     * @param string               $id                  the paused message bag's id (RFC 4122 UUID)
     * @param ?Decision            $provisionalDecision what the agents alone would decide; null when no agent decided (a suspicious review)
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline          the rules a human decides one by one
     * @param string               $question            what the final pass asked the human moderator
     * @param list<TraceEntry>     $trace
     */
    public function __construct(
        public string $id,
        public string $review,
        public EscalationReason $reason,
        public ?Decision $provisionalDecision,
        public array $violations,
        public array $borderline,
        public string $question,
        public array $trace,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * Why the final pass disagreed, when its disagreement escalated this review.
     */
    public function finalPassDisagreement(): ?string
    {
        foreach ($this->trace as $entry) {
            if ($entry->output instanceof FinalPassReview && FinalPassAgreement::Disagree === $entry->output->agreement) {
                return $entry->output->reason;
            }
        }

        return null;
    }

    /**
     * The guardrail agent's finding when it was unsure whether the review is an injection attempt.
     */
    public function suspiciousGuardrailFinding(): ?GuardrailFinding
    {
        foreach ($this->trace as $entry) {
            if (Stage::Guardrail->value === $entry->stage && $entry->output instanceof GuardrailFinding && GuardrailOutcome::Suspicious === $entry->output->outcome) {
                return $entry->output;
            }
        }

        return null;
    }
}
