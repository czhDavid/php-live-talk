<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\RuleFinding;
use App\Moderation\TraceEntry;

/**
 * One checked rule: the finding the pipeline decides on, and its trace entry.
 */
final readonly class CheckedRule
{
    public function __construct(
        public RuleFinding $finding,
        public TraceEntry $entry,
    ) {
    }
}
