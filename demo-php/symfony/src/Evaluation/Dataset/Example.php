<?php

declare(strict_types=1);

namespace App\Evaluation\Dataset;

use App\Moderation\Enum\Decision;

/**
 * One human-moderated answer from the export, with its label correction applied.
 */
final readonly class Example
{
    /**
     * @param string       $answerId             col 0, the example id
     * @param string       $reviewId             col 1, one review (submission) has several answers
     * @param string       $questionId           col 2, "17" (what's good) or "18" (what to improve)
     * @param Decision     $humanVerdict         the label scored against, after the correction
     * @param Decision     $originalHumanVerdict col 4 as exported
     * @param list<string> $labelRules           rules a correction names; empty when none are known
     */
    public function __construct(
        public string $answerId,
        public string $reviewId,
        public string $questionId,
        public string $text,
        public Decision $humanVerdict,
        public Decision $originalHumanVerdict,
        public string $answeredAt,
        public bool $labelCorrected = false,
        public array $labelRules = [],
    ) {
    }
}
