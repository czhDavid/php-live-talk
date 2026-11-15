<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Dto\BorderlineRule;
use App\Moderation\Dto\RuleFinding;
use App\Moderation\Dto\RuleViolation;
use App\Moderation\Enum\BorderlineResolution;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\RuleOutcome;

/**
 * What the rule agents found for one review: every finding, and the violated and borderline
 * rules taken from them, in rule order.
 */
final readonly class RuleChecks
{
    /**
     * @param list<RuleFinding>    $findings
     * @param list<RuleViolation>  $violations
     * @param list<BorderlineRule> $borderline
     */
    private function __construct(
        public array $findings,
        public array $violations,
        public array $borderline,
    ) {
    }

    /**
     * @param list<RuleFinding> $findings in rule order
     */
    public static function fromFindings(array $findings): self
    {
        $violations = [];
        $borderline = [];
        foreach ($findings as $finding) {
            match ($finding->outcome) {
                RuleOutcome::Violated => $violations[] = new RuleViolation($finding->ruleId, $finding->evidence, $finding->reason),
                RuleOutcome::Borderline => $borderline[] = new BorderlineRule($finding->ruleId, $finding->evidence, $finding->reason, BorderlineResolution::NotReviewed),
                RuleOutcome::Clear => null,
            };
        }

        return new self($findings, $violations, $borderline);
    }

    /**
     * What the agents alone would decide: rejected when any rule is violated.
     */
    public function provisionalDecision(): Decision
    {
        return [] === $this->violations ? Decision::Approved : Decision::Rejected;
    }
}
