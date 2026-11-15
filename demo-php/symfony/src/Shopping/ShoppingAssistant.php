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
     * @throws UnknownCustomerException   when there is no customer with that id
     * @throws ShoppingAssistantException when the model call or the agent run fails
     */
    public function chat(string $customerId, string $message): ChatTurn
    {
        // The purchase_history tool and the memory provider read the customer from here, never from
        // model arguments (CurrentCustomer fills a Symfony AI gap).
        $this->currentCustomer->set($this->customers->get($customerId));
        $userMessage = Message::ofUser($message);
        $this->failures->reset();

        try {
            $execution = $this->agent->call(new MessageBag($userMessage));
            // asText() picks the text part of a multi-part (thinking + text) reply.
            $reply = $execution->asText();
            $messages = $execution->getMessages();
        } catch (\Throwable $e) {
            throw ShoppingAssistantException::fromAgentFailure($e);
        }

        return new ChatTurn($reply, $this->toolCallsAfter($userMessage, $messages));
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
