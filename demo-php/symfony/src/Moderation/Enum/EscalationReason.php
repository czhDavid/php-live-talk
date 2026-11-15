<?php

declare(strict_types=1);

namespace App\Moderation\Enum;

/**
 * Why a review needs a human look instead of an automatic verdict.
 */
enum EscalationReason: string
{
    /** The guardrail agent was unsure whether the review is an injection attempt. */
    case GuardrailSuspicious = 'guardrail_suspicious';
    /** At least one rule finding is borderline. */
    case BorderlineFinding = 'borderline_finding';
    /** The final pass disagreed with the provisional decision; its reason is in the trace. */
    case FinalPassDisagreed = 'final_pass_disagreed';
}
