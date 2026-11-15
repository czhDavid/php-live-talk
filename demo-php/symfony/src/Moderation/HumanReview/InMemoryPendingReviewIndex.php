<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\Dto\PendingReview;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A pending index that lives only as long as the object, for runs that must not create real
 * pending reviews (the evaluation). Pair it with Symfony AI's InMemoryMessageStore.
 */
#[Exclude]
final class InMemoryPendingReviewIndex implements PendingReviewIndex
{
    /** @var array<string, PendingReview> */
    private array $pending = [];

    /** @var array<string, true> */
    private array $resolved = [];

    public function add(PendingReview $review): void
    {
        $this->pending[$review->id] = $review;
    }

    public function get(string $id): ?PendingReview
    {
        return $this->pending[$id] ?? null;
    }

    public function all(): array
    {
        return array_values($this->pending);
    }

    public function markResolved(string $id): void
    {
        unset($this->pending[$id]);
        $this->resolved[$id] = true;
    }

    public function wasResolved(string $id): bool
    {
        return isset($this->resolved[$id]);
    }
}
