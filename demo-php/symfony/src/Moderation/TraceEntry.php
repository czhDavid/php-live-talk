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

    /**
     * One-line, length-capped view of a review for the trace.
     */
    public static function summarize(string $review): string
    {
        $review = trim((string) preg_replace('/\s+/u', ' ', $review));

        return mb_strlen($review) > 80 ? mb_substr($review, 0, 79).'…' : $review;
    }
}
