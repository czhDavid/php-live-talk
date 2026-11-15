<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\Dto\PendingReview;

/**
 * Lists pending reviews. Fills a Symfony AI gap: message stores keep message bags by id but
 * can't list them, so the pending handles are indexed here, next to the message store.
 */
interface PendingReviewIndex
{
    public function add(PendingReview $review): void;

    public function get(string $id): ?PendingReview;

    /**
     * @return list<PendingReview> oldest first
     */
    public function all(): array;

    /**
     * Removes the review from the pending list and remembers that it was resolved.
     */
    public function markResolved(string $id): void;

    public function wasResolved(string $id): bool;
}
