<?php

declare(strict_types=1);

namespace App\Moderation\Guardrail;

/**
 * Thrown by {@see InjectionPatternProcessor} to abort an agent call: Symfony AI input processors
 * have no other way to stop a run.
 */
final class BlatantInjectionException extends \RuntimeException
{
    public function __construct(
        public readonly string $evidence,
    ) {
        parent::__construct(\sprintf('Blatant prompt injection detected: "%s".', $evidence));
    }
}
