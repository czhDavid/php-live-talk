<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * Why a review needs a human look instead of an automatic verdict.
 */
enum EscalationReason: string
{
    /** At least one rule finding is borderline. */
    case BorderlineFinding = 'borderline_finding';
    /** The final pass disagreed with the provisional decision; its reason is in the trace. */
    case FinalPassDisagreed = 'final_pass_disagreed';
}
