<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\RuleOutcome;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One rule agent's result for one review, returned as Symfony AI structured output
 * and validated by Symfony AI's Validator integration.
 */
final readonly class RuleFinding
{
    public function __construct(
        #[Schema(description: 'The id of the checked rule, e.g. "rule_7".')]
        #[Assert\NotBlank]
        public string $ruleId,
        public RuleOutcome $outcome,
        #[Schema(description: 'The offending text copied verbatim from the review; empty when the outcome is "clear".')]
        public string $evidence,
        #[Schema(description: 'One short sentence explaining the outcome.')]
        #[Assert\NotBlank]
        public string $reason,
    ) {
    }

    #[Assert\Callback]
    public function validateEvidence(ExecutionContextInterface $context): void
    {
        if (RuleOutcome::Clear !== $this->outcome && '' === trim($this->evidence)) {
            $context->buildViolation('A borderline or violated finding must quote its evidence.')
                ->atPath('evidence')
                ->addViolation();
        }
    }
}
