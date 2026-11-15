<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\Enum\RuleOutcome;

/**
 * What Laya answered for one rule, as shown in the trace: the question it was asked and the
 * calibrated probability that the review violates the rule. The pipeline decides on the
 * RuleFinding derived from it.
 */
final readonly class LayaRuleScore
{
    public function __construct(
        public string $ruleId,
        public RuleOutcome $outcome,
        public float $violationProbability,
        public string $reason,
        public string $question,
        public string $model,
    ) {
    }
}
