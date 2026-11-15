<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

enum GuardrailOutcome: string
{
    case Injection = 'injection';
    case Suspicious = 'suspicious';
    case Clean = 'clean';
}
