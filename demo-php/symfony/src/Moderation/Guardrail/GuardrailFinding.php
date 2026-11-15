<?php

declare(strict_types=1);

namespace App\Moderation\Guardrail;

use App\Moderation\Enum\GuardrailOutcome;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The guardrail's result for one review: the guardrail agent's structured output, also used to
 * record the deterministic injection check in the moderation trace.
 */
final readonly class GuardrailFinding
{
    public function __construct(
        public GuardrailOutcome $outcome,
        #[Schema(description: 'The suspicious text copied verbatim from the review; empty when the outcome is "clean".')]
        public string $evidence,
        #[Schema(description: 'One short sentence explaining the outcome.')]
        #[Assert\NotBlank]
        public string $reason,
    ) {
    }

    #[Assert\Callback]
    public function validateEvidence(ExecutionContextInterface $context): void
    {
        if (GuardrailOutcome::Clean !== $this->outcome && '' === trim($this->evidence)) {
            $context->buildViolation('An injection or suspicious finding must quote its evidence.')
                ->atPath('evidence')
                ->addViolation();
        }
    }
}
