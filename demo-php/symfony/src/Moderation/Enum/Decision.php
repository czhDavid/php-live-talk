<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

enum Decision: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
}
