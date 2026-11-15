<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * One exchange with the shopping assistant: its reply and the tool calls it made to get there.
 */
final readonly class ChatTurn
{
    /**
     * @param list<ToolCallTrace> $toolCalls in call order
     */
    public function __construct(
        public string $reply,
        public array $toolCalls,
    ) {
    }
}
