<?php

declare(strict_types=1);

namespace App\Moderation;

enum RuleOutcome: string
{
    case Clear = 'clear';
    case Borderline = 'borderline';
    case Violated = 'violated';
}
