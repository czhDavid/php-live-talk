<?php

declare(strict_types=1);

namespace App\Shopping;

use App\Shopping\Customer\CurrentCustomer;
use App\Shopping\Customer\CustomerMemoryProvider;
use App\Shopping\Customer\CustomerRepository;
use App\Shopping\Customer\UnknownCustomerException;
use AsyncAws\Core\Exception\Exception as AwsException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\ExceptionInterface as AgentException;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The single entry point to the shopping assistant agent (ai.yaml `shopping_assistant`), for the
 * console command, the chat page and tests.
 */
final readonly class ShoppingAssistant
{
    /** Message bag metadata key holding the id of the customer who started the conversation. */
    private const string CUSTOMER_ID = 'customer_id';

    public function __construct(
        #[Autowire(service: 'ai.agent.shopping_assistant')]
        private AgentInterface $agent,
        private SucceededToolCalls $succeeded,
        private CustomerRepository $customers,
        private CurrentCustomer $currentCustomer,
        #[Target('shopping_conversations')]
        private MessageStoreInterface $conversations,
        private CustomerMemoryProvider $memory,
    ) {
    }

    /**
     * @param string|null $conversationId the id of an earlier turn to continue that conversation; null starts a new one
     *
     * @throws UnknownCustomerException               when there is no customer with that id
     * @throws ConversationExpiredException           when the message store no longer holds that conversation (e.g. its TTL dropped it)
     * @throws ConversationOfAnotherCustomerException when another customer started that conversation
     * @throws ShoppingAssistantException           when the conversation id is not one, or the model call or the agent run fails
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
        $stored = $this->conversations->load($input->getId());
        if (null !== $conversationId && 0 === \count($stored)) {
            // Otherwise the message store would quietly restart the "continued" conversation from scratch
            // while the caller still shows its earlier turns.
            throw ConversationExpiredException::withId($conversationId);
        }
        $this->assertOwnedBy($customerId, $stored);
        // Agent::call() merges this metadata into the stored bag, so the message store keeps the owner.
        $input->getMetadata()->add(self::CUSTOMER_ID, $customerId);
        $this->succeeded->reset();

        $completed = false;
        try {
            $execution = $this->agent->call($input);
            // asText() picks the text part of a multi-part (thinking + text) reply.
            $reply = $execution->asText();
            $messages = $execution->getMessages();
            $completed = true;
        } catch (PlatformException|AgentException|AwsException $e) {
            // Symfony AI's own exceptions, plus async-aws ones, which the Bedrock bridge passes through
            // unwrapped (HTTP and credential errors). Anything else is an application bug and is not
            // reported as a model failure.
            throw ShoppingAssistantException::fromAgentFailure($e);
        } finally {
            if (!$completed) {
                $this->restore($stored);
            }
        }

        return new ChatTurn($reply, $this->toolCallsAfter($userMessage, $messages), $input->getId()->toRfc4122());
    }

    /**
     * The customer memory the agent gets on every turn for this customer (CustomerMemoryProvider).
     *
     * @throws UnknownCustomerException when there is no customer with that id
     */
    public function memoryOf(string $customerId): string
    {
        return $this->memory->memoryOf($this->customers->get($customerId));
    }

    /**
     * Fills a Symfony AI gap (1.0.0-BETA1): the message store loads any conversation by its id and has
     * no notion of who it belongs to, so continuing customer A's conversation as customer B would put
     * B's memory and purchase history next to A's messages. The owner is kept in the stored bag's
     * metadata, and a stored conversation another customer owns is refused before any model call.
     */
    private function assertOwnedBy(string $customerId, MessageBag $stored): void
    {
        if (0 === \count($stored) || $customerId === $stored->getMetadata()->get(self::CUSTOMER_ID)) {
            return;
        }

        throw ConversationOfAnotherCustomerException::withId($stored->getId()->toRfc4122(), $customerId);
    }

    /**
     * The agent's message store saves the turn's user message before the run and the conversation after
     * every tool round, so a run that fails partway (platform error, too many tool rounds) would leave
     * messages the caller never saw. Puts the conversation back as it was before the turn: gone for a new
     * one, the earlier messages for a continued one. Deleted first, because the store refuses to save a
     * bag that doesn't continue the stored one.
     */
    private function restore(MessageBag $stored): void
    {
        $this->conversations->delete($stored->getId());
        if (0 !== \count($stored)) {
            $this->conversations->save($stored);
        }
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
     * each AssistantMessage holds the tool calls of a round, each ToolCallMessage what a call returned.
     * Whether a call succeeded comes from SucceededToolCalls (a Symfony AI gap).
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
            $result = $results[$toolCall->getId()] ?? null;
            $traces[] = new ToolCallTrace(
                $toolCall->getName(),
                $toolCall->getArguments(),
                $result,
                // Not executed successfully: the result is the error text the model got back.
                $this->succeeded->contains($toolCall->getId()) ? null : ($result ?? 'The tool call got no result.'),
            );
        }

        return $traces;
    }
}
