<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;
use App\Shopping\Price;

/**
 * A t-shirt a customer bought, and whether they kept it or returned it (and why).
 */
final readonly class Purchase
{
    public function __construct(
        public \DateTimeImmutable $date,
        public Cut $cut,
        public Color $color,
        public Size $size,
        public Price $price,
        public ?string $returnReason = null,
    ) {
    }

    public function isKept(): bool
    {
        return null === $this->returnReason;
    }
}
