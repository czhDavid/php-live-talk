<?php

declare(strict_types=1);

namespace App\Evaluation\Replay;

use App\Evaluation\EvaluationException;

/**
 * A replay can't be served from the recording: it is missing, or a request differs from the
 * recorded one (the prompts, models, code or review changed). The run stops instead of scoring
 * an error row.
 */
final class ReplayException extends EvaluationException
{
}
