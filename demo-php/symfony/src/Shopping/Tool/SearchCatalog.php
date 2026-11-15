<?php

declare(strict_types=1);

namespace App\Shopping\Tool;

use App\Shopping\Catalog\Catalog;
use App\Shopping\Catalog\Variant;
use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Symfony AI generates the tool's JSON schema from this method's signature and docblock: the enums
 * become `enum` lists of their values, and the nullable parameters are optional.
 */
#[AsTool(
    name: 'search_catalog',
    description: 'Searches the store\'s t-shirt catalog. Returns every matching variant (cut, color, size) with its price. Does NOT say whether a variant is in stock: call check_stock before recommending one. Leave a filter out to match all values.',
)]
final readonly class SearchCatalog
{
    public function __construct(private Catalog $catalog)
    {
    }

    /**
     * @param Cut|null   $cut   Only t-shirts of this cut: "v_neck" or "classic_crew" (crew neck)
     * @param Color|null $color Only t-shirts of this color
     *
     * @return list<array{cut: string, color: string, size: string, price: string}>
     */
    public function __invoke(?Cut $cut = null, ?Color $color = null): array
    {
        return array_map(static fn (Variant $variant): array => [
            'cut' => $variant->cut->value,
            'color' => $variant->color->value,
            'size' => $variant->size->value,
            'price' => (string) $variant->price,
        ], $this->catalog->search($cut, $color));
    }
}
