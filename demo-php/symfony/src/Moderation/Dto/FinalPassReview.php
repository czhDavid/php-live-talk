<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\FinalPassAgreement;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The final-pass agent's judgement of the provisional decision, returned as Symfony AI structured
 * output and validated by Symfony AI's Validator integration.
 */
final readonly class FinalPassReview
{
    public function __construct(
        #[Schema(description: '"agree" when the provisional decision is right for the review as a whole, "disagree" otherwise.')]
        public FinalPassAgreement $agreement,
        #[Schema(description: 'One or two short sentences explaining the judgement.')]
        #[Assert\NotBlank]
        public string $reason,
    ) {
    }
}
