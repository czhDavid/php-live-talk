<?php

declare(strict_types=1);

namespace App\Moderation;

use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * A moderation stage failed (model or transport error, invalid structured output).
 * A review that hits this is never approved.
 */
final class ModerationException extends \RuntimeException
{
    /**
     * Wraps whatever an agent call threw, spelling out validation failures of structured output.
     */
    public static function fromAgentFailure(string $label, \Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }

        if ($e instanceof ValidationException) {
            return new self(\sprintf('%s returned invalid structured output: %s', $label, self::describeViolations($e)), previous: $e);
        }

        return new self(\sprintf('%s failed: %s', $label, $e->getMessage()), previous: $e);
    }

    private static function describeViolations(ValidationException $e): string
    {
        $violations = $e->getViolations();
        if (!$violations instanceof ConstraintViolationListInterface) {
            return $e->getMessage();
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = \sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        return implode('; ', $messages);
    }
}
