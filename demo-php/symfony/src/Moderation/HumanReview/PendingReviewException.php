<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

/**
 * A pending review can't be resolved as asked: it doesn't exist, was already resolved, is being
 * resolved by someone else right now, or the human decision doesn't fit it.
 */
final class PendingReviewException extends \DomainException
{
    public static function unknown(string $id): self
    {
        return new self(\sprintf('There is no pending review "%s".', $id));
    }

    public static function alreadyResolved(string $id): self
    {
        return new self(\sprintf('Pending review "%s" was already resolved.', $id));
    }

    public static function beingResolved(string $id): self
    {
        return new self(\sprintf('Pending review "%s" is being resolved by someone else right now.', $id));
    }

    public static function invalidDecision(string $reason): self
    {
        return new self(\sprintf('Invalid human decision: %s', $reason));
    }
}
