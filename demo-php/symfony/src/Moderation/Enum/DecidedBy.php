<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

enum DecidedBy: string
{
    case Guardrail = 'guardrail';
    case EmptyReviewShortcut = 'empty_review_shortcut';
    case Agents = 'agents';
    case Human = 'human';
}
