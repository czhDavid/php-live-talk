<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\Enum\BorderlineResolution;

final readonly class BorderlineRule
{
    public function __construct(
        public string $ruleId,
        public string $evidence,
        public string $reason,
        public BorderlineResolution $resolution,
    ) {
    }
}
