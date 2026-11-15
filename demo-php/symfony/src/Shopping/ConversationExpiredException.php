<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * A customer tried to continue a conversation the message store no longer holds: its TTL dropped it, or it
 * never existed. The caller should start a new conversation.
 */
final class ConversationExpiredException extends \DomainException
{
    public static function withId(string $conversationId): self
    {
        return new self(\sprintf('Conversation "%s" has expired.', $conversationId));
    }
}
