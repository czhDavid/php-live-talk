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
    /**
     * Stock per cut and color, by size in Size::cases() order (XS, S, M, L, XL, XXL), ordered by cut and
     * color. A 0 is a deliberately sold-out variant.
     *
     * @var list<array{Cut, Color, list<int>}>
     */
    private const array STOCK = [
        [Cut::VNeck, Color::Black, [4, 9, 12, 10, 6, 3]],
        [Cut::VNeck, Color::White, [0, 5, 8, 9, 4, 2]],
        [Cut::VNeck, Color::Navy, [3, 6, 7, 8, 5, 2]],
        [Cut::VNeck, Color::Grey, [2, 4, 6, 5, 3, 1]],
        [Cut::VNeck, Color::Green, [2, 3, 0, 4, 2, 1]],
        [Cut::ClassicCrew, Color::Black, [5, 10, 14, 12, 8, 0]],
        [Cut::ClassicCrew, Color::White, [3, 8, 11, 0, 5, 2]],
        [Cut::ClassicCrew, Color::Navy, [4, 7, 9, 11, 6, 3]],
        [Cut::ClassicCrew, Color::Grey, [2, 6, 8, 7, 4, 2]],
        [Cut::ClassicCrew, Color::Green, [1, 4, 5, 6, 3, 1]],
    ];

    /** @var list<Variant> */
    private readonly array $variants;

    public function __construct()
    {
        $variants = [];
        foreach (self::STOCK as [$cut, $color, $stockBySize]) {
            foreach (Size::cases() as $i => $size) {
                $variants[] = new Variant($cut, $color, $size, self::priceOf($cut), $stockBySize[$i]);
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

    private static function priceOf(Cut $cut): Price
    {
        return match ($cut) {
            Cut::VNeck => new Price(2490),
            Cut::ClassicCrew => new Price(1990),
        };
    }
}
