<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\ShopController;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Uid\UuidV7;

final class ShopControllerTest extends WebTestCase
{
    /**
     * The message bags sent to the model, collected after each submit (the platform's trace resets
     * with every request, so it is gone after the redirect).
     *
     * @var list<MessageBag>
     */
    private array $modelRequests = [];

    public function testSendingAMessageRendersTheReplyTheToolTraceAndTheMemoryPanel(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'green', 'size' => 'M']),
            'The green v-neck is sold out in M, but the black one is in stock.',
        );

        $this->send($client, 'maya', 'Do you have the green v-neck in M?');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-test=turn]');
        self::assertSelectorTextContains('[data-test=turn] [data-test=user-message]', 'Do you have the green v-neck in M?');
        self::assertSelectorTextContains('[data-test=turn] [data-test=reply]', 'The green v-neck is sold out in M, but the black one is in stock.');
        self::assertSelectorTextContains('[data-test=turn] [data-tool=check_stock]', '"size":"M"');
        self::assertSelectorTextContains('[data-test=turn] [data-tool=check_stock]', '"in_stock":false');

        self::assertSelectorTextContains('[data-test=memory]', 'Name: Maya');
        self::assertSelectorTextContains('[data-test=memory]', 'T-shirt size: M');
        self::assertSelectorTextContains('[data-test=memory]', 'Prefers v-necks');
        $memory = trim($client->getCrawler()->filter('[data-test=memory] pre')->text(normalizeWhitespace: false));
        self::assertStringContainsString($memory, $this->systemPromptOfRequest(0), 'the panel shows exactly what the agent got');
    }

    public function testASuggestedPromptFollowUpContinuesTheConversationAndKeepsEarlierTraces(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'XXXL']),
            'We go up to XXL.',
            'The white v-neck is brighter.',
        );

        $this->send($client, 'maya', 'Navy v-neck in XXXL?');
        $conversationId = $client->getCrawler()->filter('[data-test=conversation-id]')->text();
        $this->clickSuggestedPrompt($client, 'Something brighter?');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-test=turn]');
        self::assertSelectorTextContains('[data-test=turn]:nth-child(2) [data-test=user-message]', 'Something brighter?');
        self::assertSelectorTextContains('[data-test=turn]:nth-child(2) [data-test=reply]', 'The white v-neck is brighter.');
        self::assertSelectorTextContains('[data-test=turn]:nth-child(2) [data-test=tool-trace]', 'No tool calls');
        // The first turn's failed tool call is still shown as failed (kept in the session, not in the stored bag).
        self::assertSelectorTextContains('[data-test=turn]:nth-child(1) [data-tool=check_stock].is-failed', 'failed');
        self::assertSelectorTextSame('[data-test=conversation-id]', $conversationId);
        self::assertSame(
            [['user', 'Navy v-neck in XXXL?'], ['assistant', 'We go up to XXL.'], ['user', 'Something brighter?']],
            self::conversationOf($this->modelRequests[array_key_last($this->modelRequests)]),
            'the follow-up sends the earlier exchange to the model',
        );
    }

    public function testSuggestedPromptsAreSubmitButtonsOfTheChatForm(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/shop/maya');

        $buttons = $crawler->filter('form[name=chat] [data-test=suggested-prompts] button[type=submit]');
        self::assertSame(\count(ShopController::SUGGESTED_PROMPTS), $buttons->count(), 'rendered by the Form component inside the chat form');
        foreach ($buttons as $button) {
            self::assertInstanceOf(\DOMElement::class, $button);
            self::assertStringStartsWith('chat[', $button->getAttribute('name'));
            self::assertTrue($button->hasAttribute('formnovalidate'), 'the browser must not block a prompt while the message field is empty');
        }
    }

    public function testASuggestedPromptWinsOverTextTypedInTheMessageField(): void
    {
        $client = $this->client();
        $this->model()->replyForAgent('shopping_assistant', 'The black v-neck in M.');
        $crawler = $client->request('GET', '/shop/maya');

        $this->submitAndFollow($client, $crawler->selectButton('Pick me a new t-shirt')->form(['chat[message]' => 'half-typed']));

        self::assertSelectorTextSame('[data-test=turn] [data-test=user-message]', 'Maya: Pick me a new t-shirt');
    }

    public function testOnlyTheLatestTurnsToolTraceStartsOpen(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent(
            'shopping_assistant',
            self::toolCall('purchase_history', []),
            'The black v-neck in M.',
            self::toolCall('check_stock', ['cut' => 'v_neck', 'color' => 'white', 'size' => 'M']),
            'The white v-neck in M.',
        );
        $this->send($client, 'maya', 'Pick me a new t-shirt');
        $this->clickSuggestedPrompt($client, 'Something brighter?');

        self::assertSelectorExists('[data-test=turn]:nth-child(1) details[data-test=tool-trace]:not([open])');
        self::assertSelectorExists('[data-test=turn]:nth-child(2) details[data-test=tool-trace][open]');
    }

    public function testNewConversationClearsTheChat(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent('shopping_assistant', 'The navy v-neck is a classic.', 'Welcome back!');
        $this->send($client, 'maya', 'Pick me a v-neck t-shirt');

        $client->submit($client->getCrawler()->filter('[data-test=new-conversation]')->form());
        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test=turn]');
        self::assertSelectorNotExists('[data-test=conversation-id]');

        $this->send($client, 'maya', 'Hello again');
        self::assertSame([['user', 'Hello again']], self::conversationOf($this->modelRequests[1]), 'a fresh conversation');
    }

    public function testAMessageAfterTheStoredConversationExpiredStartsAFreshOneWithANotice(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent('shopping_assistant', 'The navy v-neck is a classic.', 'The white v-neck is brighter.');
        $this->send($client, 'maya', 'Pick me a v-neck t-shirt');
        $expired = $client->getCrawler()->filter('[data-test=conversation-id]')->text();

        // The message store's TTL drops the conversation; the session still lists its turns.
        $store = self::getContainer()->get('ai.message_store.cache.shopping_conversations');
        self::assertInstanceOf(MessageStoreInterface::class, $store);
        $store->delete(UuidV7::fromString($expired));

        $this->send($client, 'maya', 'Something brighter?');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=notice]', 'expired');
        self::assertSelectorCount(1, '[data-test=turn]');
        self::assertSelectorTextContains('[data-test=turn] [data-test=reply]', 'The white v-neck is brighter.');
        self::assertNotSame($expired, $client->getCrawler()->filter('[data-test=conversation-id]')->text());
        self::assertSame([['user', 'Something brighter?']], self::conversationOf($this->modelRequests[1]), 'the model starts with no history');
    }

    public function testSwitchingCustomerShowsASeparateConversation(): void
    {
        $client = $this->client();
        $this->model()->replyInSequenceForAgent('shopping_assistant', 'The navy v-neck is a classic.', 'A white crew neck in L.', 'The grey v-neck.');
        $this->send($client, 'maya', 'Pick me a v-neck t-shirt');
        $mayasConversation = $client->getCrawler()->filter('[data-test=conversation-id]')->text();

        $client->click($client->getCrawler()->filter('[data-test=customers] a')->selectLink('Tom')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test=turn]');
        self::assertSelectorTextContains('[data-test=memory]', 'Name: Tom');
        self::assertSelectorTextContains('[data-test=memory]', 'T-shirt size: L');

        $this->send($client, 'tom', 'Pick me a new t-shirt');
        self::assertSame([['user', 'Pick me a new t-shirt']], self::conversationOf($this->modelRequests[1]));
        self::assertSelectorCount(1, '[data-test=turn]');
        self::assertNotSame($mayasConversation, $client->getCrawler()->filter('[data-test=conversation-id]')->text());

        // Maya's conversation is still there when switching back.
        $client->click($client->getCrawler()->filter('[data-test=customers] a')->selectLink('Maya')->link());
        self::assertSelectorTextContains('[data-test=turn] [data-test=reply]', 'The navy v-neck is a classic.');
        self::assertSelectorTextSame('[data-test=conversation-id]', $mayasConversation);
    }

    public function testAnEmptyMessageFailsValidationWithoutCallingTheModel(): void
    {
        $client = $this->client();

        $this->send($client, 'maya', "  \n ");

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Type a message for the assistant.');
        self::assertSame([], $this->modelRequests);
    }

    public function testAnOverlongMessageFailsValidation(): void
    {
        $client = $this->client();

        $this->send($client, 'maya', str_repeat('a', 1001));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'too long');
        self::assertSame([], $this->modelRequests);
    }

    public function testAPlatformFailureShowsAnErrorWithA502(): void
    {
        $client = $this->client();
        $this->model()->replyForAgent('shopping_assistant', static fn (): never => throw new ServerException(503, 'Bedrock is unavailable.'));

        $this->send($client, 'maya', 'Pick me a new t-shirt');

        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('[data-test=error]', 'Bedrock is unavailable.');
        self::assertSelectorNotExists('[data-test=turn]');
        self::assertSelectorTextContains('textarea', 'Pick me a new t-shirt');
    }

    public function testAnUnknownCustomerIsNotFound(): void
    {
        $client = $this->client();

        $client->request('GET', '/shop/nobody');

        self::assertResponseStatusCodeSame(404);
    }

    public function testThePageShowsTheCustomersPromptsLabelsAndLinksBothDemos(): void
    {
        $client = $this->client();

        $client->request('GET', '/shop');
        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSame(['Maya', 'Tom', 'Nina'], $client->getCrawler()->filter('[data-test=customers] a')->each(static fn ($link): string => $link->text()));
        self::assertSame(
            ['Pick me a new t-shirt', 'Something brighter?', 'How many are left in my size?'],
            $client->getCrawler()->filter('[data-test=suggested-prompts] button')->each(static fn ($button): string => $button->text()),
        );
        self::assertSelectorExists('.tag-ai');
        self::assertSelectorTextContains('body', 'Fills a gap: CurrentCustomer');
        self::assertSelectorExists('.site-nav a[href="/"]');
        self::assertSelectorExists('.site-nav a[href="/shop"][aria-current=page]');

        $client->request('GET', '/');
        self::assertSelectorExists('.site-nav a[href="/shop"]');
    }

    /**
     * One kernel for the whole test, so scripted replies, the session and the message store survive the requests.
     */
    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();

        return $client;
    }

    private function send(KernelBrowser $client, string $customerId, string $message): void
    {
        $crawler = $client->request('GET', '/shop/'.$customerId);
        $this->submitAndFollow($client, $crawler->selectButton('Send')->form(['chat[message]' => $message]));
    }

    private function clickSuggestedPrompt(KernelBrowser $client, string $prompt): void
    {
        $this->submitAndFollow($client, $client->getCrawler()->filter('[data-test=suggested-prompts]')->selectButton($prompt)->form());
    }

    /**
     * The conversational messages of a model request (no system prompt, no tool rounds) as [role, text] pairs.
     *
     * @return list<array{string, string|null}>
     */
    private static function conversationOf(MessageBag $request): array
    {
        return array_map(
            static fn ($message): array => [$message->getRole()->value, $message->asText()],
            $request->withoutSystemMessage()->withoutToolMessages()->getMessages(),
        );
    }

    private function submitAndFollow(KernelBrowser $client, Form $form): void
    {
        $client->submit($form);
        foreach ($this->platform()->getCalls() as $call) {
            self::assertInstanceOf(MessageBag::class, $call['input']);
            $this->modelRequests[] = $call['input'];
        }
        if ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function toolCall(string $name, array $arguments): ToolCallResult
    {
        static $id = 0;

        return new ToolCallResult([new ToolCall('toolu_web_'.++$id, $name, $arguments)]);
    }

    private function systemPromptOfRequest(int $index): string
    {
        self::assertArrayHasKey($index, $this->modelRequests);

        return (string) $this->modelRequests[$index]->getSystemMessage()?->getContent();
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
