<?php

declare(strict_types=1);

namespace App\Shopping\Catalog;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;

/**
 * The store's t-shirt catalog with stock per variant. Read-only.
 */
interface Catalog
{
    /**
     * Every variant matching the given filters (null matches all), ordered by cut, color, size.
     *
     * @return list<Variant>
     */
    public function search(?Cut $cut = null, ?Color $color = null): array;

    /**
     * The catalog holds every cut × color × size, so a variant always exists.
     */
    public function variant(Cut $cut, Color $color, Size $size): Variant;
}
