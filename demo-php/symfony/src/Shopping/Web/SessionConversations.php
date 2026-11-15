<?php

declare(strict_types=1);

namespace App\Shopping\Web;

use App\Shopping\ChatTurn;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The chat page's conversation per demo customer, kept in the session: the exchanges so far, the
 * last one carrying the conversation id to continue with.
 *
 * Fills a Symfony AI gap (1.0.0-BETA1): the message store keeps the messages and tool calls, but a
 * failed tool call's ToolCallMessage holds only the error text, with nothing marking it as failed (see
 * SucceededToolCalls). To render past turns' tool traces with their failure flags, the page keeps the
 * ChatTurn values here instead of rebuilding them from the stored message bag.
 */
final readonly class SessionConversations
{
    private const string KEY = 'shopping.conversations';

    public function __construct(private RequestStack $requestStack)
    {
    }

    /**
     * @return list<ChatExchange>
     */
    public function exchangesOf(string $customerId): array
    {
        return $this->all()[$customerId] ?? [];
    }

    /**
     * The id to continue this customer's conversation with, null when there is none yet.
     */
    public function conversationIdOf(string $customerId): ?string
    {
        $exchanges = $this->exchangesOf($customerId);

        return [] === $exchanges ? null : $exchanges[array_key_last($exchanges)]->turn->conversationId;
    }

    public function record(string $customerId, string $message, ChatTurn $turn): void
    {
        $all = $this->all();
        $all[$customerId][] = new ChatExchange($message, $turn);
        $this->requestStack->getSession()->set(self::KEY, $all);
    }

    public function clear(string $customerId): void
    {
        $all = $this->all();
        unset($all[$customerId]);
        $this->requestStack->getSession()->set(self::KEY, $all);
    }

    /**
     * @return array<string, list<ChatExchange>>
     */
    private function all(): array
    {
        /** @var array<string, list<ChatExchange>> $all */
        $all = $this->requestStack->getSession()->get(self::KEY, []);

        return $all;
    }
}
