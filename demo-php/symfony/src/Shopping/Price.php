<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * A t-shirt price in euro cents, shown to the customer as e.g. "€24.90".
 */
final readonly class Price implements \Stringable
{
    public function __construct(public int $cents)
    {
    }

    public function __toString(): string
    {
        return \sprintf('€%d.%02d', intdiv($this->cents, 100), $this->cents % 100);
    }
}
