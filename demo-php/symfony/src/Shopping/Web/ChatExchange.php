<?php

declare(strict_types=1);

namespace App\Shopping\Web;

use App\Shopping\ChatTurn;

/**
 * What the customer said on the chat page and the assistant's turn in answer to it.
 */
final readonly class ChatExchange
{
    public function __construct(
        public string $message,
        public ChatTurn $turn,
    ) {
    }
}
