<?php

declare(strict_types=1);

namespace App\Shopping\Enum;

/**
 * How a customer likes their t-shirts to fit.
 */
enum Fit: string
{
    case Slim = 'slim';
    case Regular = 'regular';
    case Relaxed = 'relaxed';
}
