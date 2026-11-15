<?php

declare(strict_types=1);

namespace App\Evaluation\Enum;

/**
 * How an evaluation run reaches the model.
 */
enum EvaluationMode: string
{
    /** Real model calls, nothing kept. */
    case Live = 'live';
    /** Real model calls, each example's HTTP exchanges written to a cassette in the run's directory. */
    case Record = 'record';
    /** No model calls: every response comes from a recorded run's cassettes. */
    case Replay = 'replay';
}
