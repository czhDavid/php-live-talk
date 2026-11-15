<?php

declare(strict_types=1);

namespace App\Moderation;

enum DecidedBy: string
{
    case Guardrail = 'guardrail';
    case EmptyReviewShortcut = 'empty_review_shortcut';
    case Agents = 'agents';
    case Human = 'human';
}
