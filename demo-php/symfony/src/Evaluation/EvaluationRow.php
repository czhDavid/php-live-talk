<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Enum\Outcome;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * One scored example of an evaluation run: one line of the run's rows.jsonl.
 */
final readonly class EvaluationRow
{
    /**
     * @param list<string>               $labelRules       rules named by a label correction
     * @param ?Decision                  $pipelineDecision the verdict, or the provisional decision of an escalation; null on error and
     *                                                     for a suspicious escalation (the guardrail was unsure, so no agent decided)
     * @param ?string                    $decidedBy        who decided an automatic outcome (guardrail, empty_review_shortcut, agents)
     * @param ?string                    $escalationReason why an escalated example went to human review
     * @param list<string>               $violatedRules    rules the agents found violated, in rule order
     * @param list<string>               $borderlineRules  rules the agents found borderline
     * @param list<array<string, mixed>> $trace            stage, decision, duration, tokens, model and output of each stage
     * @param ?float                     $costUsd          estimated cost of this review from the configured prices; null when a model has no price
     */
    public function __construct(
        public string $answerId,
        public string $reviewId,
        public string $questionId,
        public string $text,
        public string $answeredAt,
        public Decision $humanVerdict,
        public Decision $originalHumanVerdict,
        public bool $labelCorrected,
        public array $labelRules,
        public Outcome $outcome,
        public ?Decision $pipelineDecision,
        public ?string $decidedBy,
        public ?string $escalationReason,
        public array $violatedRules,
        public array $borderlineRules,
        public int $promptTokens,
        public int $completionTokens,
        public float $durationMs,
        public array $trace,
        public ?string $error = null,
        public ?float $costUsd = null,
    ) {
    }

    #[Ignore]
    public function agrees(): bool
    {
        return $this->hasAgentDecision() && $this->pipelineDecision === $this->humanVerdict;
    }

    /**
     * Whether the pipeline decided (automatically, or provisionally before escalating). Not after an
     * error, and not for a suspicious escalation: no agent saw that review. Rows written before
     * suspicious escalations lost their provisional decision still carry one; it is ignored here.
     */
    #[Ignore]
    public function hasAgentDecision(): bool
    {
        return null !== $this->pipelineDecision && !$this->isSuspiciousEscalation();
    }

    #[Ignore]
    public function isSuspiciousEscalation(): bool
    {
        return Outcome::Escalated === $this->outcome && EscalationReason::GuardrailSuspicious->value === $this->escalationReason;
    }

    #[Ignore]
    public function isAutomatic(): bool
    {
        return Outcome::Approved === $this->outcome || Outcome::Rejected === $this->outcome;
    }
}
