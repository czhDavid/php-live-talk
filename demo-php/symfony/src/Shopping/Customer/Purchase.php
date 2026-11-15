<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;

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
        public int $priceInCents,
        public ?string $returnReason = null,
    ) {
    }

    public function isKept(): bool
    {
        return null === $this->returnReason;
    }

    /**
     * The price paid as shown to the customer, e.g. "€24.90".
     */
    public function price(): string
    {
        return \sprintf('€%d.%02d', intdiv($this->priceInCents, 100), $this->priceInCents % 100);
    }
}
