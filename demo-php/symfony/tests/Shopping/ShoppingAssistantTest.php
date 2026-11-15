<?php

declare(strict_types=1);

namespace App\Tests\Shopping;

use App\Shopping\ChatTurn;
use App\Shopping\ConversationExpiredException;
use App\Shopping\ConversationOfAnotherCustomerException;
use App\Shopping\Customer\UnknownCustomerException;
use App\Shopping\ShoppingAssistant;
use App\Shopping\ShoppingAssistantException;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class ShoppingAssistantTest extends KernelTestCase
{
    public function testAPickMeATurnCallsPurchaseHistorySearchCatalogAndCheckStockInOrderWithResultsFromTheStore(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('purchase_history', []),
            self::toolCall('search_catalog', ['cut' => 'v_neck', 'color' => 'black']),
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'black', 'size' => 'M']),
            'You sent back the crew neck as too tight, so: the black v-neck in M for €24.90.',
        );

        $turn = $this->chat('Pick me a new t-shirt', customerId: 'maya');

        self::assertSame('You sent back the crew neck as too tight, so: the black v-neck in M for €24.90.', $turn->reply);
        self::assertSame(['purchase_history', 'search_catalog', 'check_stock'], array_map(static fn ($call): string => $call->name, $turn->toolCalls));
        [$history, $search, $stock] = $turn->toolCalls;
        foreach ($turn->toolCalls as $call) {
            self::assertNull($call->error, $call->name.' succeeded');
        }

        self::assertContains(
            ['date' => '2025-06-02', 'cut' => 'classic_crew', 'color' => 'white', 'size' => 'M', 'price' => '€19.90', 'kept' => false, 'return_reason' => 'Too tight across the chest and shoulders.'],
            self::decode($history->result),
        );
        self::assertSame([
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'XS', 'price' => '€24.90'],
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'S', 'price' => '€24.90'],
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'M', 'price' => '€24.90'],
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'L', 'price' => '€24.90'],
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'XL', 'price' => '€24.90'],
            ['cut' => 'v_neck', 'color' => 'black', 'size' => 'XXL', 'price' => '€24.90'],
        ], self::decode($search->result));
        self::assertSame(['cut' => 'v_neck', 'color' => 'black', 'size' => 'M', 'in_stock' => true, 'quantity_left' => 12], self::decode($stock->result));
    }

    public function testTheAgentSearchesTheCatalogChecksStockAndTheTurnCarriesBothToolCalls(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('search_catalog', ['cut' => 'v_neck', 'color' => 'navy']),
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'M']),
            'I recommend the navy v-neck in M for €24.90.',
        );

        $turn = $this->chat('Pick me a v-neck t-shirt in M');

        self::assertSame('I recommend the navy v-neck in M for €24.90.', $turn->reply);
        self::assertCount(2, $turn->toolCalls);

        [$search, $stock] = $turn->toolCalls;
        self::assertSame('search_catalog', $search->name);
        self::assertSame(['cut' => 'v_neck', 'color' => 'navy'], $search->arguments);
        self::assertNull($search->error);
        $variants = self::decode($search->result);
        self::assertCount(6, $variants, 'one navy v-neck per size XS–XXL');
        self::assertContains(['cut' => 'v_neck', 'color' => 'navy', 'size' => 'M', 'price' => '€24.90'], $variants);
        foreach ($variants as $variant) {
            self::assertIsArray($variant);
            self::assertArrayNotHasKey('stock', $variant, 'stock is only revealed by check_stock');
        }

        self::assertSame('check_stock', $stock->name);
        self::assertSame(['cut' => 'v_neck', 'color' => 'navy', 'size' => 'M'], $stock->arguments);
        self::assertNull($stock->error);
        self::assertSame(['cut' => 'v_neck', 'color' => 'navy', 'size' => 'M', 'in_stock' => true, 'quantity_left' => 7], self::decode($stock->result));
    }

    public function testASoldOutVariantIsReportedOutOfStock(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'green', 'size' => 'M']),
            'The green v-neck is sold out in M.',
        );

        $turn = $this->chat('Do you have the green v-neck in M?');

        self::assertCount(1, $turn->toolCalls);
        self::assertSame(['cut' => 'v_neck', 'color' => 'green', 'size' => 'M', 'in_stock' => false, 'quantity_left' => 0], self::decode($turn->toolCalls[0]->result));
    }

    /**
     * Demo story (b): the crew-neck buyer's obvious next color for work, white, is sold out in his size, so the
     * agent has to move on to a color he doesn't own that is in stock.
     */
    public function testTheCrewNeckBuyersObviousPickIsSoldOutInHisSizeButGreenIsInStock(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'classic_crew', 'color' => 'white', 'size' => 'L']),
            self::toolCall('check_stock', ['cut' => 'classic_crew', 'color' => 'green', 'size' => 'L']),
            'The white crew neck is sold out in L; the green one is in stock.',
        );

        $turn = $this->chat('Pick me a new t-shirt', customerId: 'tom');

        self::assertFalse(self::decode($turn->toolCalls[0]->result)['in_stock']);
        self::assertTrue(self::decode($turn->toolCalls[1]->result)['in_stock']);
    }

    public function testAnInvalidToolArgumentGoesBackToTheModelAsAToolErrorInsteadOfThrowing(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'XXXL']),
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'XXL']),
            'We go up to XXL: the navy v-neck in XXL is in stock.',
        );

        $turn = $this->chat('Navy v-neck in XXXL?');

        self::assertSame('We go up to XXL: the navy v-neck in XXL is in stock.', $turn->reply);
        self::assertCount(2, $turn->toolCalls);
        [$failed, $retried] = $turn->toolCalls;
        self::assertSame(['cut' => 'v_neck', 'color' => 'navy', 'size' => 'XXXL'], $failed->arguments);
        self::assertNotNull($failed->error);
        self::assertStringContainsString('size', $failed->error);
        self::assertNull($retried->error);
        self::assertTrue(self::decode($retried->result)['in_stock']);

        // The model's second request carries the error as the result of its first tool call.
        $secondRequest = $this->platform()->getCalls()[1]['input'];
        self::assertInstanceOf(MessageBag::class, $secondRequest);
        $toolResults = array_values(array_filter($secondRequest->getMessages(), static fn ($message): bool => $message instanceof ToolCallMessage));
        self::assertCount(1, $toolResults);
        self::assertSame($failed->result, $toolResults[0]->asText());
        self::assertStringContainsString('"XS", "S", "M", "L", "XL", "XXL"', (string) $failed->result, 'the model learns the allowed sizes');
    }

    public function testACallToAToolTheAgentDoesNotHaveIsTracedAsFailed(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('find_jeans', ['size' => 'M']),
            'We only sell t-shirts.',
        );

        $turn = $this->chat('Find me jeans');

        self::assertSame('find_jeans', $turn->toolCalls[0]->name);
        self::assertNotNull($turn->toolCalls[0]->error);
        self::assertStringContainsString('Tool "find_jeans" was not found', $turn->toolCalls[0]->error);
    }

    public function testADeniedToolCallIsTracedAsFailed(): void
    {
        self::getContainer()->get('event_dispatcher')->addListener(
            ToolCallRequested::class,
            static fn (ToolCallRequested $event) => $event->deny('Stock checks are paused.'),
        );
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'M']),
            'I can\'t check stock right now.',
        );

        $turn = $this->chat('Is the navy v-neck in stock in M?');

        self::assertSame('Stock checks are paused.', $turn->toolCalls[0]->error);
    }

    public function testAThinkingPlusTextReplyGivesOnlyTheTextAsTheReply(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            new MultiPartResult([new ThinkingResult('The customer wants a v-neck.'), new TextResult('Which size do you wear?')]),
        );

        $turn = $this->chat('Pick me a v-neck t-shirt');

        self::assertSame('Which size do you wear?', $turn->reply);
        self::assertSame([], $turn->toolCalls);
    }

    public function testTheRequestSentToTheModelCarriesTheCurrentCustomersMemory(): void
    {
        $this->model()->replyForAgent('shopping_assistant', 'Hi Maya!');

        $this->chat('Pick me a new t-shirt', customerId: 'maya');

        $system = $this->systemPromptOfRequest(0);
        self::assertStringContainsString('# Conversation Memory', $system, 'Symfony AI\'s MemoryInputProcessor added the memory');
        self::assertStringContainsString('Maya', $system);
        self::assertStringContainsString('T-shirt size: M', $system);
        self::assertStringContainsString('Fit: regular', $system);
        self::assertStringContainsString('Prefers v-necks', $system);
        self::assertStringContainsString('AGENT_ID: shopping_assistant', $system, 'the system prompt is still there');

        $this->model()->replyForAgent('shopping_assistant', 'Hi Tom!');
        $this->chat('Pick me a new t-shirt', customerId: 'tom');

        $system = $this->systemPromptOfRequest(1);
        self::assertStringContainsString('Tom', $system);
        self::assertStringContainsString('T-shirt size: L', $system);
        self::assertStringNotContainsString('Maya', $system, 'only the current customer\'s memory');
    }

    public function testPurchaseHistoryReturnsOnlyTheCurrentCustomersPurchasesIncludingReturns(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('purchase_history', []),
            'You returned a crew neck as too tight.',
        );

        $turn = $this->chat('What did I buy before?', customerId: 'maya');

        self::assertCount(1, $turn->toolCalls);
        self::assertSame('purchase_history', $turn->toolCalls[0]->name);
        self::assertSame([], $turn->toolCalls[0]->arguments, 'the customer is never a model-supplied argument');
        self::assertNull($turn->toolCalls[0]->error);
        self::assertSame([
            ['date' => '2025-03-14', 'cut' => 'v_neck', 'color' => 'navy', 'size' => 'M', 'price' => '€24.90', 'kept' => true, 'return_reason' => null],
            ['date' => '2025-06-02', 'cut' => 'classic_crew', 'color' => 'white', 'size' => 'M', 'price' => '€19.90', 'kept' => false, 'return_reason' => 'Too tight across the chest and shoulders.'],
            ['date' => '2025-09-21', 'cut' => 'v_neck', 'color' => 'grey', 'size' => 'M', 'price' => '€24.90', 'kept' => true, 'return_reason' => null],
        ], self::decode($turn->toolCalls[0]->result));

        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('purchase_history', []),
            'You own navy, black and grey crew necks.',
        );

        $turn = $this->chat('What did I buy before?', customerId: 'tom');

        self::assertSame([
            ['date' => '2024-11-08', 'cut' => 'classic_crew', 'color' => 'navy', 'size' => 'L', 'price' => '€19.90', 'kept' => true, 'return_reason' => null],
            ['date' => '2025-02-19', 'cut' => 'classic_crew', 'color' => 'black', 'size' => 'L', 'price' => '€19.90', 'kept' => true, 'return_reason' => null],
            ['date' => '2025-08-30', 'cut' => 'classic_crew', 'color' => 'grey', 'size' => 'L', 'price' => '€19.90', 'kept' => true, 'return_reason' => null],
        ], self::decode($turn->toolCalls[0]->result));
    }

    public function testANewCustomerHasAnEmptyPurchaseHistory(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('purchase_history', []),
            'Welcome! Let me pick something bright for you.',
        );

        $turn = $this->chat('Pick me a new t-shirt', customerId: 'nina');

        self::assertNull($turn->toolCalls[0]->error);
        self::assertSame([], self::decode($turn->toolCalls[0]->result));
    }

    public function testAnUnknownCustomerThrowsWithoutCallingTheModel(): void
    {
        try {
            $this->chat('Pick me a new t-shirt', customerId: 'nobody');
            self::fail('Expected an UnknownCustomerException.');
        } catch (UnknownCustomerException $e) {
            self::assertSame('There is no customer "nobody".', $e->getMessage());
        }

        self::assertSame([], $this->platform()->getCalls());
    }

    public function testAPlatformFailureIsWrappedInTheDomainException(): void
    {
        $this->model()->replyForAgent('shopping_assistant', static fn (): never => throw new ServerException(503, 'Bedrock is down.'));

        $this->expectException(ShoppingAssistantException::class);
        $this->expectExceptionMessage('Bedrock is down.');

        $this->chat('Pick me a t-shirt');
    }

    public function testAnApplicationBugIsNotReportedAsAModelFailure(): void
    {
        $this->model()->replyForAgent('shopping_assistant', static fn (): never => throw new \LogicException('A bug in the app.'));

        try {
            $this->chat('Pick me a t-shirt');
            self::fail('Expected the LogicException.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(ShoppingAssistantException::class, $e);
            self::assertInstanceOf(\LogicException::class, $e);
            self::assertSame('A bug in the app.', $e->getMessage());
        }
    }

    public function testAFailedContinuedTurnLeavesTheConversationAsItWasBeforeTheTurn(): void
    {
        $this->model()->replyForAgent('shopping_assistant', 'The navy v-neck is a classic.');
        $first = $this->chat('Pick me a v-neck t-shirt');

        // One tool round (saved by the message store), then the platform fails.
        $replies = [self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'white', 'size' => 'M'])];
        $this->model()->replyForAgent('shopping_assistant', static function () use (&$replies): ToolCallResult {
            return array_shift($replies) ?? throw new ServerException(503, 'Bedrock is down.');
        });
        try {
            $this->chat('Something brighter?', $first->conversationId);
            self::fail('Expected a ShoppingAssistantException.');
        } catch (ShoppingAssistantException) {
        }

        $this->model()->replyForAgent('shopping_assistant', 'The white v-neck is brighter.');
        $this->chat('Anything brighter?', $first->conversationId);

        $lastRequest = $this->platform()->getCalls()[array_key_last($this->platform()->getCalls())]['input'];
        self::assertSame(
            [['user', 'Pick me a v-neck t-shirt'], ['assistant', 'The navy v-neck is a classic.'], ['user', 'Anything brighter?']],
            self::conversationOf($lastRequest),
            'neither the failed turn\'s message nor its tool round was kept',
        );
    }

    public function testAFailedNewConversationIsNotKept(): void
    {
        // More tool rounds than the agent's max_tool_calls (10): the run throws MaxIterationsExceededException.
        $this->model()->replyForAgent('shopping_assistant', static fn (): ToolCallResult => self::toolCall('purchase_history', []));

        try {
            $this->chat('Pick me a new t-shirt');
            self::fail('Expected a ShoppingAssistantException.');
        } catch (ShoppingAssistantException) {
        }

        $request = $this->platform()->getCalls()[0]['input'];
        self::assertInstanceOf(MessageBag::class, $request);
        $store = self::getContainer()->get('ai.message_store.cache.shopping_conversations');
        self::assertInstanceOf(MessageStoreInterface::class, $store);
        self::assertSame([], $store->load($request->getId())->getMessages());
    }

    public function testASecondTurnWithTheSameConversationIdSendsTheEarlierExchangeToTheModel(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            'The navy v-neck is a classic.',
            'The white v-neck is brighter.',
        );

        $first = $this->chat('Pick me a v-neck t-shirt');
        $second = $this->chat('Something brighter?', $first->conversationId);

        self::assertSame('The white v-neck is brighter.', $second->reply);
        self::assertSame($first->conversationId, $second->conversationId);
        self::assertSame(
            [['user', 'Pick me a v-neck t-shirt'], ['assistant', 'The navy v-neck is a classic.'], ['user', 'Something brighter?']],
            self::conversationOf($this->platform()->getCalls()[1]['input']),
        );
    }

    public function testAContinuedTurnTracesOnlyItsOwnToolCallsNotTheStoredOnes(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('search_catalog', ['cut' => 'v_neck']),
            'We have v-necks in five colours.',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'white', 'size' => 'L']),
            'The white v-neck is in stock in L.',
        );

        $first = $this->chat('Pick me a v-neck t-shirt');
        $second = $this->chat('Do you have the white one in L?', $first->conversationId);

        self::assertSame(['search_catalog'], array_map(static fn ($call): string => $call->name, $first->toolCalls));
        self::assertCount(1, $second->toolCalls);
        self::assertSame('check_stock', $second->toolCalls[0]->name);
        self::assertSame(['cut' => 'v_neck', 'color' => 'white', 'size' => 'L'], $second->toolCalls[0]->arguments);
        self::assertNotNull($second->toolCalls[0]->result);
    }

    public function testATurnWithoutAConversationIdStartsANewEmptyConversation(): void
    {
        $this->model()->replyInSequenceForAgent('shopping_assistant', 'The navy v-neck is a classic.', 'Which size do you wear?');

        $first = $this->chat('Pick me a v-neck t-shirt');
        $second = $this->chat('Pick me a crew neck t-shirt');

        self::assertNotSame($first->conversationId, $second->conversationId);
        self::assertSame([['user', 'Pick me a crew neck t-shirt']], self::conversationOf($this->platform()->getCalls()[1]['input']));
    }

    public function testTwoConversationsDoNotShareHistory(): void
    {
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            'The navy v-neck is a classic.',
            'The black crew neck goes with everything.',
            'The white v-neck is brighter.',
            'The grey crew neck is a bit lighter.',
        );

        $vNeck = $this->chat('Pick me a v-neck t-shirt');
        $crew = $this->chat('Pick me a crew neck t-shirt');
        $this->chat('Something brighter?', $vNeck->conversationId);
        $this->chat('Something lighter?', $crew->conversationId);

        $calls = $this->platform()->getCalls();
        self::assertSame(
            [['user', 'Pick me a v-neck t-shirt'], ['assistant', 'The navy v-neck is a classic.'], ['user', 'Something brighter?']],
            self::conversationOf($calls[2]['input']),
        );
        self::assertSame(
            [['user', 'Pick me a crew neck t-shirt'], ['assistant', 'The black crew neck goes with everything.'], ['user', 'Something lighter?']],
            self::conversationOf($calls[3]['input']),
        );
    }

    public function testAContinuedConversationCarriesTheCustomerMemoryExactlyOnce(): void
    {
        $this->model()->replyInSequenceForAgent('shopping_assistant', 'The navy v-neck is a classic.', 'The white v-neck is brighter.');

        $first = $this->chat('Pick me a v-neck t-shirt', customerId: 'maya');
        $this->chat('Something brighter?', $first->conversationId, 'maya');

        $system = $this->systemPromptOfRequest(1);
        self::assertSame(1, substr_count($system, '# Conversation Memory'));
        self::assertSame(1, substr_count($system, '## Current customer'));
        self::assertSame(1, substr_count($system, 'AGENT_ID: shopping_assistant'));
    }

    public function testAnotherCustomerCannotContinueAConversation(): void
    {
        $this->model()->replyForAgent('shopping_assistant', 'The navy v-neck is a classic.');
        $mayas = $this->chat('Pick me a v-neck t-shirt', customerId: 'maya');

        try {
            $this->chat('What did I buy before?', $mayas->conversationId, 'tom');
            self::fail('Expected a ConversationOfAnotherCustomerException.');
        } catch (ConversationOfAnotherCustomerException $e) {
            self::assertStringContainsString($mayas->conversationId, $e->getMessage());
        }

        self::assertCount(1, $this->platform()->getCalls(), 'no model call for the refused turn');

        // Maya's conversation is untouched and she can still continue it.
        $this->model()->replyForAgent('shopping_assistant', 'The white v-neck is brighter.');
        $this->chat('Something brighter?', $mayas->conversationId, 'maya');
        self::assertSame(
            [['user', 'Pick me a v-neck t-shirt'], ['assistant', 'The navy v-neck is a classic.'], ['user', 'Something brighter?']],
            self::conversationOf($this->platform()->getCalls()[1]['input']),
        );
    }

    public function testContinuingAConversationTheStoreNoLongerHoldsThrowsWithoutCallingTheModel(): void
    {
        $expired = Uuid::v7()->toRfc4122(); // e.g. dropped by the store's TTL

        try {
            $this->chat('Something brighter?', $expired);
            self::fail('Expected a ConversationExpiredException.');
        } catch (ConversationExpiredException $e) {
            self::assertStringContainsString($expired, $e->getMessage());
        }

        self::assertSame([], $this->platform()->getCalls());
    }

    public function testAMalformedConversationIdIsRejected(): void
    {
        $this->expectException(ShoppingAssistantException::class);
        $this->expectExceptionMessage('"not-a-conversation" is not a conversation id.');

        $this->chat('Something brighter?', 'not-a-conversation');
    }

    private function chat(string $message, ?string $conversationId = null, string $customerId = 'maya'): ChatTurn
    {
        return self::getContainer()->get(ShoppingAssistant::class)->chat($customerId, $message, $conversationId);
    }

    /**
     * The non-system messages of a model request as [role, text] pairs.
     *
     * @return list<array{string, string|null}>
     */
    private static function conversationOf(mixed $input): array
    {
        self::assertInstanceOf(MessageBag::class, $input);

        return array_map(
            static fn ($message): array => [$message->getRole()->value, $message->asText()],
            $input->withoutSystemMessage()->getMessages(),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function toolCall(string $name, array $arguments): ToolCallResult
    {
        static $id = 0;

        return new ToolCallResult([new ToolCall('toolu_'.++$id, $name, $arguments)]);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(?string $json): array
    {
        self::assertNotNull($json);
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function systemPromptOfRequest(int $index): string
    {
        $input = $this->platform()->getCalls()[$index]['input'] ?? null;
        self::assertInstanceOf(MessageBag::class, $input);

        return (string) $input->getSystemMessage()?->getContent();
    }

    private function platform(): TraceablePlatform
    {
        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);

        return $platform;
    }

    private function model(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }
}
