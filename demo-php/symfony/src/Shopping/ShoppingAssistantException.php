<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * A chat turn failed (model or transport error, too many tool rounds, a malformed conversation id).
 */
final class ShoppingAssistantException extends \RuntimeException
{
    public static function fromAgentFailure(\Throwable $e): self
    {
        return $e instanceof self ? $e : new self(\sprintf('The shopping assistant failed: %s', $e->getMessage()), previous: $e);
    }

    public static function unknownConversation(string $conversationId): self
    {
        return new self(\sprintf('"%s" is not a conversation id.', $conversationId));
    }
}
