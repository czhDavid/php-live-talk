<?php

declare(strict_types=1);

namespace App\Shopping\Enum;

/**
 * The five colors every cut comes in.
 */
enum Color: string
{
    case Black = 'black';
    case White = 'white';
    case Navy = 'navy';
    case Grey = 'grey';
    case Green = 'green';
}
