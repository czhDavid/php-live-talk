<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\Dto\CheckedRule;
use App\Moderation\ModerationException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The rule-check stage of the moderation pipeline: one rule finding per policy rule. Everything
 * around it (guardrail, empty-review shortcut, human review, final pass, the workflow) stays in
 * ReviewModerator, so swapping the rule checker swaps only how the rules are judged.
 *
 * Implementations are tagged with their RuleEngine value (#[AsTaggedItem]) and picked by
 * ReviewModerators.
 */
#[AutoconfigureTag]
interface RuleChecker
{
    /**
     * @return iterable<CheckedRule> one per rule, in rule order, yielded as each check finishes
     *                               so every stage is announced as it happens
     *
     * @throws ModerationException when a check fails; the review is then never approved
     */
    public function check(string $review): iterable;
}
