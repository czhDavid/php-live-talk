<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * A customer tried to continue a conversation that another customer started.
 */
final class ConversationOfAnotherCustomerException extends \DomainException
{
    public static function withId(string $conversationId, string $customerId): self
    {
        return new self(\sprintf('Conversation "%s" does not belong to customer "%s".', $conversationId, $customerId));
    }
}
