<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * One stage of the moderation trace: the domain record the UI, the console and the evaluation
 * reports read.
 *
 * Fills a Symfony AI gap: TraceableAgent and TraceablePlatform record every model call for the
 * profiler, but give no per-stage domain record with the stage's decision, duration and token
 * usage (and stages without a model call, such as the pattern check, aren't recorded at all).
 * TraceEntry sits next to them, not instead of them: the profiler still shows the raw calls.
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
     * Records a finished stage: the duration since `$startedAt`, and the token usage from the
     * result metadata of the stage's model call (Symfony AI's `token_usage`), if it made one.
     *
     * @param int              $startedAt `hrtime(true)` taken when the stage started
     * @param ?ResultInterface $result    the stage's agent execution or result; null for a stage without a model call
     */
    public static function record(string $stage, string $inputSummary, object $output, string $decision, int $startedAt, ?ResultInterface $result = null): self
    {
        $tokenUsage = $result?->getMetadata()->get('token_usage');

        return new self(
            stage: $stage,
            inputSummary: $inputSummary,
            output: $output,
            decision: $decision,
            durationMs: (hrtime(true) - $startedAt) / 1e6,
            tokenUsage: $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null,
        );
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
