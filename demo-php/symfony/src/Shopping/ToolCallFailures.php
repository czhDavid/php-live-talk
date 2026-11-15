<?php

declare(strict_types=1);

namespace App\Shopping;

use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Fills a Symfony AI gap (1.0.0-BETA1): the message bag holds every tool call and the result the
 * model got back, but with the fault-tolerant toolbox a failed call's result is just error text, with
 * nothing marking it as an error. ToolCallFailed carries the exception but not the tool call (or its
 * id), so this pairs it with the ToolCallRequested event dispatched just before it. That holds
 * because the agent uses the sequential tool executor (the default), which runs one call at a time.
 * Remove it once ToolCallFailed carries the ToolCall or the ToolCallMessage marks failures.
 */
final class ToolCallFailures implements ResetInterface
{
    private ?string $currentCallId = null;

    /** @var array<string, string> error message by tool call id */
    private array $errors = [];

    #[AsEventListener]
    public function onRequested(ToolCallRequested $event): void
    {
        $this->currentCallId = $event->getToolCall()->getId();
    }

    #[AsEventListener]
    public function onFailed(ToolCallFailed $event): void
    {
        if (null !== $this->currentCallId) {
            $this->errors[$this->currentCallId] = $event->getException()->getMessage();
        }
    }

    public function errorOf(string $toolCallId): ?string
    {
        return $this->errors[$toolCallId] ?? null;
    }

    public function reset(): void
    {
        $this->currentCallId = null;
        $this->errors = [];
    }
}
