<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\StageDecision;

/**
 * The output of a trace stage that deliberately didn't run (decision StageDecision::Skipped).
 */
final readonly class SkippedStage
{
    public function __construct(
        public string $reason,
    ) {
    }
}
