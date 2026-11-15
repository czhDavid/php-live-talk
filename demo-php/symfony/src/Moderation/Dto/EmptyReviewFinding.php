<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

/**
 * Output of the empty-review shortcut stage, for the moderation trace.
 */
final readonly class EmptyReviewFinding
{
    public function __construct(
        public bool $empty,
        public string $reason,
    ) {
    }
}
