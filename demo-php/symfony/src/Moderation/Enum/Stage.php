<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * The fixed stages of the moderation trace (TraceEntry::$stage). Rule checks are the one open-ended
 * stage: each `rule_*` agent in ai.yaml is its own stage, named after the agent (see ruleStage()).
 */
enum Stage: string
{
    public const string RULE_PREFIX = 'rule_';

    /** The deterministic injection pattern check; no model call. */
    case InjectionCheck = 'injection_check';
    /** The guardrail agent. */
    case Guardrail = 'guardrail';
    /** The deterministic empty-review shortcut; no model call. */
    case EmptyReview = 'empty_review';
    /** A human moderator: the pause, and later the human decision. */
    case HumanReview = 'human_review';
    /** The final-pass agent. */
    case FinalPass = 'final_pass';

    public static function isRule(string $stage): bool
    {
        return str_starts_with($stage, self::RULE_PREFIX);
    }

    /**
     * What a trace stage is, for grouping and styling; an unknown stage is StageKind::Other.
     */
    public static function kindOf(string $stage): StageKind
    {
        if (self::isRule($stage)) {
            return StageKind::Rule;
        }

        return match (self::tryFrom($stage)) {
            self::InjectionCheck, self::Guardrail => StageKind::Guardrail,
            self::EmptyReview => StageKind::Shortcut,
            self::HumanReview => StageKind::Human,
            self::FinalPass => StageKind::Final,
            null => StageKind::Other,
        };
    }
}
