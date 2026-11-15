<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Enum\RuleEngine;
use App\Moderation\RuleCheck\RuleChecker;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * The moderation pipeline per rule engine: the same ReviewModerator (guardrail, human review,
 * final pass, workflow), with the RuleChecker tagged with that engine's value.
 */
final readonly class ReviewModerators
{
    /**
     * @param ServiceLocator<RuleChecker> $ruleCheckers by RuleEngine value
     */
    public function __construct(
        private ReviewModerator $moderator,
        #[AutowireLocator(RuleChecker::class)]
        private ServiceLocator $ruleCheckers,
    ) {
    }

    public function for(RuleEngine $engine): ReviewModerator
    {
        return $this->moderator->withRuleChecker($this->ruleCheckers->get($engine->value));
    }
}
