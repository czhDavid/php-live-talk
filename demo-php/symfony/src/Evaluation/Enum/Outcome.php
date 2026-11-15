<?php

declare(strict_types=1);

namespace App\Evaluation\Enum;

/**
 * How the pipeline handled one example in an evaluation run.
 */
enum Outcome: string
{
    /** Approved automatically (by the agents or the empty-review shortcut). */
    case Approved = 'approved';
    /** Rejected automatically (by the guardrail or the agents). */
    case Rejected = 'rejected';
    /** Sent to human review; nothing was decided automatically. */
    case Escalated = 'escalated';
    /** The moderation failed (model, transport or validation error); left out of the metrics. */
    case Error = 'error';
}
