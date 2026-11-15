<?php

declare(strict_types=1);

namespace App\Moderation\Guardrail;

enum GuardrailOutcome: string
{
    case Injection = 'injection';
    case Suspicious = 'suspicious';
    case Clean = 'clean';
}
