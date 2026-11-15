<?php

declare(strict_types=1);

namespace App\Demo;

final readonly class SampleReview
{
    public function __construct(
        public string $label,
        public string $text,
        /** What the original policy (or, for injections, the spec) expects. */
        public string $expected,
        public bool $injection = false,
    ) {
    }
}
