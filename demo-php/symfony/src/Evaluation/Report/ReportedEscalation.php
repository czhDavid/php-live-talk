<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use App\Moderation\Enum\FinalPassAgreement;
use App\Moderation\Enum\Stage;

/**
 * An escalated example from a report row, shaped like a PendingReview for the moderation timeline
 * (without an id: an evaluation run has nothing to resolve).
 */
final readonly class ReportedEscalation
{
    /**
     * @param list<array{ruleId: string, evidence: string, reason: string}> $violations
     * @param list<array{ruleId: string, evidence: string, reason: string}> $borderline
     * @param list<TraceEntry>                                              $trace
     */
    public function __construct(
        public ?Decision $provisionalDecision,
        public EscalationReason $reason,
        public array $violations,
        public array $borderline,
        public array $trace,
    ) {
    }

    /**
     * Why the final pass disagreed, when its disagreement escalated this example.
     */
    public function finalPassDisagreement(): ?string
    {
        foreach ($this->trace as $entry) {
            if (Stage::FinalPass->value === $entry->stage && FinalPassAgreement::Disagree->value === $entry->decision) {
                $reason = get_object_vars($entry->output)['reason'] ?? null;

                return \is_string($reason) ? $reason : '';
            }
        }

        return null;
    }
}
