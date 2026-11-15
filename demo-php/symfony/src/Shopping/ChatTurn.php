<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * One exchange with the shopping assistant: its reply, the tool calls it made to get there and the
 * conversation it belongs to.
 */
final readonly class ChatTurn
{
    /**
     * @param list<ToolCallTrace> $toolCalls      in call order, this turn's only
     * @param string              $conversationId pass it to the next chat() call to continue the conversation
     */
    public function __construct(
        public string $reply,
        public array $toolCalls,
        public string $conversationId,
    ) {
    }
}
