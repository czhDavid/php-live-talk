<?php

declare(strict_types=1);

namespace App\Moderation;

enum Decision: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
}
