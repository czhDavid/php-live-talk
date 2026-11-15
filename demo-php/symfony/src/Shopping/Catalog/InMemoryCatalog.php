<?php

declare(strict_types=1);

namespace App\Shopping\Catalog;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;
use App\Shopping\Price;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The demo store's hard-coded catalog: 2 cuts × 5 colors × 6 sizes. Some variants are sold out on
 * purpose, so the demo can show the agent checking stock and steering around them.
 */
#[AsAlias(Catalog::class)]
final class InMemoryCatalog implements Catalog
{
    private const array PRICE_IN_CENTS = [
        'v_neck' => 2490,
        'classic_crew' => 1990,
    ];

    /**
     * Stock per cut and color, by size XS, S, M, L, XL, XXL. A 0 is a deliberately sold-out variant.
     */
    private const array STOCK = [
        'v_neck' => [
            'black' => [4, 9, 12, 10, 6, 3],
            'white' => [0, 5, 8, 9, 4, 2],
            'navy' => [3, 6, 7, 8, 5, 2],
            'grey' => [2, 4, 6, 5, 3, 1],
            'green' => [2, 3, 0, 4, 2, 1],
        ],
        'classic_crew' => [
            'black' => [5, 10, 14, 12, 8, 0],
            'white' => [3, 8, 11, 0, 5, 2],
            'navy' => [4, 7, 9, 11, 6, 3],
            'grey' => [2, 6, 8, 7, 4, 2],
            'green' => [1, 4, 5, 6, 3, 1],
        ],
    ];

    /** @var list<Variant> */
    private readonly array $variants;

    public function __construct()
    {
        $variants = [];
        foreach (Cut::cases() as $cut) {
            foreach (Color::cases() as $color) {
                foreach (Size::cases() as $i => $size) {
                    $variants[] = new Variant($cut, $color, $size, new Price(self::PRICE_IN_CENTS[$cut->value]), self::STOCK[$cut->value][$color->value][$i]);
                }
            }
        }
        $this->variants = $variants;
    }

    public function search(?Cut $cut = null, ?Color $color = null): array
    {
        return array_values(array_filter(
            $this->variants,
            static fn (Variant $variant): bool => (null === $cut || $variant->cut === $cut) && (null === $color || $variant->color === $color),
        ));
    }

    public function variant(Cut $cut, Color $color, Size $size): Variant
    {
        foreach ($this->variants as $variant) {
            if ($variant->cut === $cut && $variant->color === $color && $variant->size === $size) {
                return $variant;
            }
        }

        throw new \LogicException(\sprintf('The catalog has no %s %s in %s.', $color->value, $cut->value, $size->value));
    }
}
