<?php

declare(strict_types=1);

namespace App\Moderation;

use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * One stage of the moderation trace.
 */
final readonly class TraceEntry
{
    public function __construct(
        public string $stage,
        public string $inputSummary,
        public object $output,
        public string $decision,
        public float $durationMs,
        public ?TokenUsageInterface $tokenUsage,
    ) {
    }
}
