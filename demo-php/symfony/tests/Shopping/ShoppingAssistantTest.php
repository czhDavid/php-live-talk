<?php

declare(strict_types=1);

namespace App\Tests\Shopping;

use App\Shopping\ChatTurn;
use App\Shopping\ShoppingAssistant;
use App\Shopping\ShoppingAssistantException;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ShoppingAssistantTest extends KernelTestCase
{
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

    public function testAPlatformFailureIsWrappedInTheDomainException(): void
    {
        $this->model()->replyForAgent('shopping_assistant', static fn (): never => throw new \RuntimeException('Bedrock is down.'));

        $this->expectException(ShoppingAssistantException::class);
        $this->expectExceptionMessage('Bedrock is down.');

        $this->chat('Pick me a t-shirt');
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

    public function testAMalformedConversationIdIsRejected(): void
    {
        $this->expectException(ShoppingAssistantException::class);
        $this->expectExceptionMessage('"not-a-conversation" is not a conversation id.');

        $this->chat('Something brighter?', 'not-a-conversation');
    }

    private function chat(string $message, ?string $conversationId = null): ChatTurn
    {
        return self::getContainer()->get(ShoppingAssistant::class)->chat($message, $conversationId);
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
