<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use App\Moderation\Dto\PendingReview;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * The pending index in the same cache pool as the `pending_reviews` message store. Fills a
 * Symfony AI gap (message stores can't list their contents). One cache item holds every
 * pending handle plus the ids already resolved; read-modify-write is serialized with
 * symfony/lock so concurrent writers don't lose each other's updates.
 */
#[AsAlias(PendingReviewIndex::class)]
final readonly class CachePendingReviewIndex implements PendingReviewIndex
{
    private const string KEY = 'pending_review_index';

    public function __construct(
        #[Autowire(service: 'cache.pending_reviews')]
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
    ) {
    }

    public function add(PendingReview $review): void
    {
        $this->update(static function (array $index) use ($review): array {
            $index['pending'][$review->id] = $review;

            return $index;
        });
    }

    public function get(string $id): ?PendingReview
    {
        return $this->read()['pending'][$id] ?? null;
    }

    public function all(): array
    {
        return array_values($this->read()['pending']);
    }

    public function markResolved(string $id): void
    {
        $this->update(static function (array $index) use ($id): array {
            unset($index['pending'][$id]);
            $index['resolved'][$id] = true;

            return $index;
        });
    }

    public function wasResolved(string $id): bool
    {
        return isset($this->read()['resolved'][$id]);
    }

    /**
     * @return array{pending: array<string, PendingReview>, resolved: array<string, true>}
     */
    private function read(): array
    {
        $item = $this->cache->getItem(self::KEY);
        /** @var array{pending: array<string, PendingReview>, resolved: array<string, true>} $index */
        $index = $item->isHit() ? $item->get() : ['pending' => [], 'resolved' => []];

        return $index;
    }

    /**
     * @param \Closure(array{pending: array<string, PendingReview>, resolved: array<string, true>}): array{pending: array<string, PendingReview>, resolved: array<string, true>} $change
     */
    private function update(\Closure $change): void
    {
        $lock = $this->locks->createLock(self::KEY);
        $lock->acquire(true);
        try {
            $this->cache->save($this->cache->getItem(self::KEY)->set($change($this->read())));
        } finally {
            $lock->release();
        }
    }
}
