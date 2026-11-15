<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use App\Shopping\Enum\Fit;
use App\Shopping\Enum\Size;

/**
 * A demo customer: their profile (size, fit) and the style preferences they stated.
 */
final readonly class Customer
{
    public function __construct(
        public string $id,
        public string $displayName,
        public Size $size,
        public Fit $fit,
        public string $stylePreferences,
    ) {
    }
}
