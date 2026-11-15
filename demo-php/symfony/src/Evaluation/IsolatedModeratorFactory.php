<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Moderation\Enum\RuleEngine;
use App\Moderation\HumanReview\InMemoryPendingReviewIndex;
use App\Moderation\ReviewModerator;
use App\Moderation\ReviewModerators;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;

/**
 * Derives a ReviewModerator from the real one, with the given rule engine, Symfony AI's
 * InMemoryMessageStore and an InMemoryPendingReviewIndex in place of the real human-review
 * storage, so an evaluation run never creates real pending reviews. Each call returns a fresh,
 * empty pair.
 */
final readonly class IsolatedModeratorFactory
{
    public function __construct(
        private ReviewModerators $moderators,
    ) {
    }

    public function create(RuleEngine $engine = RuleEngine::Agents): ReviewModerator
    {
        return $this->moderators->for($engine)->withHumanReviewStorage(new InMemoryMessageStore(), new InMemoryPendingReviewIndex());
    }
}
