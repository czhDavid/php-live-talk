<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\Decision;
use App\Moderation\Enum\HumanRuleDecision;
use App\Moderation\HumanReview\PendingReviewException;

/**
 * What a human moderator decided on a pending review: either the whole review approved or
 * rejected, or each borderline rule marked violated or clear. Authoritative: the verdict is
 * assembled from it in code, and the final pass can only record a disagreement.
 */
final readonly class HumanDecision
{
    /**
     * @param array<string, HumanRuleDecision> $rules borderline rule id => decision; empty for a whole-review decision
     */
    private function __construct(
        public ?Decision $wholeReview,
        public array $rules,
        public ?string $note,
    ) {
    }

    public static function approve(?string $note = null): self
    {
        return new self(Decision::Approved, [], self::normalizeNote($note));
    }

    public static function reject(?string $note = null): self
    {
        return new self(Decision::Rejected, [], self::normalizeNote($note));
    }

    /**
     * @param array<string, HumanRuleDecision> $rules one decision per borderline rule, by rule id
     */
    public static function perRule(array $rules, ?string $note = null): self
    {
        if ([] === $rules) {
            throw PendingReviewException::invalidDecision('A per-rule decision needs at least one rule.');
        }

        return new self(null, $rules, self::normalizeNote($note));
    }

    private static function normalizeNote(?string $note): ?string
    {
        $note = null === $note ? null : trim($note);

        return '' === $note ? null : $note;
    }
}
