<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * The kind of a trace stage (Stage::kindOf()): one step of the pipeline timeline.
 */
enum StageKind: string
{
    case Guardrail = 'guardrail';
    case Shortcut = 'shortcut';
    case Rule = 'rule';
    case Human = 'human';
    case Final = 'final';
    /** A stage the pipeline doesn't know; still drawn, generically. */
    case Other = 'stage';
}
