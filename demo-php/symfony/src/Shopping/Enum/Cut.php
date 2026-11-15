<?php

declare(strict_types=1);

namespace App\Shopping\Enum;

/**
 * The two t-shirt cuts the demo store sells.
 */
enum Cut: string
{
    case VNeck = 'v_neck';
    case ClassicCrew = 'classic_crew';
}
