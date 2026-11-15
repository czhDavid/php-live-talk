<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Moderation\HumanReview\InMemoryPendingReviewIndex;
use App\Moderation\ReviewModerator;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;

/**
 * Derives a ReviewModerator from the real one, with Symfony AI's InMemoryMessageStore and an
 * InMemoryPendingReviewIndex in place of the real human-review storage, so an evaluation run
 * never creates real pending reviews. Each call returns a fresh, empty pair.
 */
final readonly class IsolatedModeratorFactory
{
    public function __construct(
        private ReviewModerator $moderator,
    ) {
    }

    public function create(): ReviewModerator
    {
        return $this->moderator->withHumanReviewStorage(new InMemoryMessageStore(), new InMemoryPendingReviewIndex());
    }
}
