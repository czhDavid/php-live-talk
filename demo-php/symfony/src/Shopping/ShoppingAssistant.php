<?php

declare(strict_types=1);

namespace App\Shopping;

use App\Shopping\Customer\CurrentCustomer;
use App\Shopping\Customer\CustomerRepository;
use App\Shopping\Customer\UnknownCustomerException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The single entry point to the shopping assistant agent (ai.yaml `shopping_assistant`), for the
 * console command, the chat page and tests.
 */
final readonly class ShoppingAssistant
{
    public function __construct(
        #[Autowire(service: 'ai.agent.shopping_assistant')]
        private AgentInterface $agent,
        private ToolCallFailures $failures,
        private CustomerRepository $customers,
        private CurrentCustomer $currentCustomer,
    ) {
    }

    /**
     * @param string|null $conversationId the id of an earlier turn to continue that conversation; null starts a new one
     *
     * @throws UnknownCustomerException   when there is no customer with that id
     * @throws ShoppingAssistantException when the conversation id is not one, or the model call or the agent run fails
     */
    public function chat(string $customerId, string $message, ?string $conversationId = null): ChatTurn
    {
        // The purchase_history tool and the memory provider read the customer from here, never from
        // model arguments (CurrentCustomer fills a Symfony AI gap).
        $this->currentCustomer->set($this->customers->get($customerId));
        $userMessage = Message::ofUser($message);
        // The agent's message store (ai.yaml) keeps the conversation under the message bag's id, prepends
        // the stored messages to this one and saves the result.
        $input = null === $conversationId
            ? new MessageBag($userMessage)
            : MessageBag::forId(self::conversationUid($conversationId), $userMessage);
        $this->failures->reset();

        try {
            $execution = $this->agent->call($input);
            // asText() picks the text part of a multi-part (thinking + text) reply.
            $reply = $execution->asText();
            $messages = $execution->getMessages();
        } catch (\Throwable $e) {
            throw ShoppingAssistantException::fromAgentFailure($e);
        }

        return new ChatTurn($reply, $this->toolCallsAfter($userMessage, $messages), $input->getId()->toRfc4122());
    }

    private static function conversationUid(string $conversationId): UuidV7
    {
        $uid = Uuid::isValid($conversationId) ? Uuid::fromString($conversationId) : null;
        if (!$uid instanceof UuidV7) {
            throw ShoppingAssistantException::unknownConversation($conversationId);
        }

        return $uid;
    }

    /**
     * The tool calls the agent made after the given user message, read from the run's message bag:
     * each AssistantMessage holds the tool calls of a round, each ToolCallMessage what a call returned. Whether a call failed comes from ToolCallFailures (a Symfony AI gap).
     *
     * @return list<ToolCallTrace>
     */
    private function toolCallsAfter(UserMessage $userMessage, MessageBag $messages): array
    {
        $calls = [];
        $results = [];
        $afterUserMessage = false;
        foreach ($messages->getMessages() as $message) {
            if (!$afterUserMessage) {
                $afterUserMessage = $message->getId()->equals($userMessage->getId());
                continue;
            }
            if ($message instanceof AssistantMessage) {
                foreach ($message->getToolCalls() as $toolCall) {
                    $calls[] = $toolCall;
                }
            } elseif ($message instanceof ToolCallMessage) {
                $results[$message->getToolCall()->getId()] = $message->asText();
            }
        }

        $traces = [];
        foreach ($calls as $toolCall) {
            $traces[] = new ToolCallTrace(
                $toolCall->getName(),
                $toolCall->getArguments(),
                $results[$toolCall->getId()] ?? null,
                $this->failures->errorOf($toolCall->getId()),
            );
        }

        return $traces;
    }
}
