<?php

declare(strict_types=1);

namespace App\Shopping\Catalog;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;

/**
 * One sellable t-shirt: a cut in a color and a size, with its price and how many are left.
 */
final readonly class Variant
{
    public function __construct(
        public Cut $cut,
        public Color $color,
        public Size $size,
        public int $priceInCents,
        public int $stock,
    ) {
    }

    public function isInStock(): bool
    {
        return $this->stock > 0;
    }

    /**
     * The price as shown to the customer, e.g. "€24.90".
     */
    public function price(): string
    {
        return \sprintf('€%d.%02d', intdiv($this->priceInCents, 100), $this->priceInCents % 100);
    }
}
