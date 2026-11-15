<?php

declare(strict_types=1);

namespace App\Shopping\Enum;

/**
 * T-shirt sizes, smallest first.
 */
enum Size: string
{
    case XS = 'XS';
    case S = 'S';
    case M = 'M';
    case L = 'L';
    case XL = 'XL';
    case XXL = 'XXL';
}
