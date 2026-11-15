<?php

declare(strict_types=1);

namespace App\Shopping;

/**
 * A tool call the agent made in a chat turn.
 */
final readonly class ToolCallTrace
{
    /**
     * @param array<string, mixed> $arguments as the model sent them
     * @param string|null          $result    what the model got back (the tool's JSON, or the error text when the call failed)
     * @param string|null          $error     why the call failed (the error text the model got back), null when it succeeded
     */
    public function __construct(
        public string $name,
        public array $arguments,
        public ?string $result,
        public ?string $error = null,
    ) {
    }
}
