<?php

declare(strict_types=1);

namespace App\Form;

use App\Moderation\HumanReview\HumanDecision;
use App\Moderation\HumanReview\HumanRuleDecision;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Data of the resolve form on the pending page. Not readonly on purpose: the Form component
 * writes into it. Which submit button was pressed says whether it is a per-rule decision or
 * a whole-review approve/reject (see ResolveReviewType).
 */
final class ResolveReviewSubmission
{
    public const int NOTE_MAX_LENGTH = 2000;

    /**
     * @param array<string, HumanRuleDecision|null> $rules borderline rule id => decision
     */
    public function __construct(
        public array $rules = [],
        #[Assert\Length(max: self::NOTE_MAX_LENGTH)]
        public ?string $note = null,
    ) {
    }

    /**
     * @param string $action the pressed button: ResolveReviewType::DECIDE_RULES, APPROVE or REJECT
     */
    public function toDecision(string $action): HumanDecision
    {
        return match ($action) {
            ResolveReviewType::APPROVE => HumanDecision::approve($this->note),
            ResolveReviewType::REJECT => HumanDecision::reject($this->note),
            ResolveReviewType::DECIDE_RULES => HumanDecision::perRule(array_filter($this->rules), $this->note),
            default => throw new \LogicException(\sprintf('Unknown resolve action "%s".', $action)),
        };
    }
}
