<?php

declare(strict_types=1);

namespace App\Shopping\Tool;

use App\Shopping\Catalog\Catalog;
use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Symfony AI generates the tool's JSON schema from this method's signature and docblock. A value
 * outside an enum fails argument resolution, and the agent's fault-tolerant toolbox hands the error
 * back to the model as the tool result.
 */
#[AsTool(
    name: 'check_stock',
    description: 'Checks whether one t-shirt variant (cut, color and size) is in stock and how many are left. Call it for every variant before recommending it.',
)]
final readonly class CheckStock
{
    public function __construct(private Catalog $catalog)
    {
    }

    /**
     * @param Cut   $cut   The cut: "v_neck" or "classic_crew" (crew neck)
     * @param Color $color The color
     * @param Size  $size  The size, from XS to XXL
     *
     * @return array{cut: string, color: string, size: string, in_stock: bool, quantity_left: int}
     */
    public function __invoke(Cut $cut, Color $color, Size $size): array
    {
        $variant = $this->catalog->variant($cut, $color, $size);

        return [
            'cut' => $cut->value,
            'color' => $color->value,
            'size' => $size->value,
            'in_stock' => $variant->isInStock(),
            'quantity_left' => $variant->stock,
        ];
    }
}
