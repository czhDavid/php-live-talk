<?php

declare(strict_types=1);

namespace App\Shopping;

use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Fills a Symfony AI gap (1.0.0-BETA1): the message bag holds every tool call and the result the
 * model got back, but with the fault-tolerant toolbox a failed call's result is just error text, with
 * nothing marking it as an error. ToolCallFailed doesn't cover every failure either: a call to a tool
 * the agent doesn't have, or one a ToolCallRequested listener denies, never dispatches it.
 *
 * So this records the calls that succeeded instead: ToolCallSucceeded carries the ToolResult and with
 * it the tool call id. A traced call without a success was not executed or failed. (A
 * ToolCallRequested listener that sets a result would also count as not executed; this app has none.)
 * Remove it once the ToolCallMessage marks failures.
 */
final class SucceededToolCalls implements ResetInterface
{
    /** @var array<string, true> by tool call id */
    private array $ids = [];

    #[AsEventListener]
    public function onSucceeded(ToolCallSucceeded $event): void
    {
        $this->ids[$event->getResult()->getToolCall()->getId()] = true;
    }

    public function contains(string $toolCallId): bool
    {
        return isset($this->ids[$toolCallId]);
    }

    public function reset(): void
    {
        $this->ids = [];
    }
}
