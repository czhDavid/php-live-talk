<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * What judges the policy rules (RuleCheck\RuleChecker). The rest of the pipeline is the same for both.
 */
enum RuleEngine: string
{
    /** One Claude agent per rule (`rule_*` in ai.yaml). */
    case Agents = 'agents';
    /** The Laya decision model on local Ollama, one yes/no question per rule. */
    case Laya = 'laya';

    public function label(): string
    {
        return match ($this) {
            self::Agents => 'Claude rule agents',
            self::Laya => 'Laya decision model',
        };
    }
}
