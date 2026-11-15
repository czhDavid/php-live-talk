<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

final readonly class RuleViolation
{
    public function __construct(
        public string $ruleId,
        public string $evidence,
        public string $reason,
    ) {
    }
}
