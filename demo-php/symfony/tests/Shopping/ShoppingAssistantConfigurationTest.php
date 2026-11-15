<?php

declare(strict_types=1);

namespace App\Tests\Shopping;

use App\Shopping\ShoppingAssistant;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class ShoppingAssistantConfigurationTest extends KernelTestCase
{
    public function testTheModelIsOfferedExactlyTheThreeShopToolsWithEnumConstrainedParameters(): void
    {
        $tools = $this->firstRequest()['options']['tools'] ?? null;
        self::assertIsArray($tools);

        $byName = [];
        foreach ($tools as $tool) {
            self::assertInstanceOf(Tool::class, $tool);
            $byName[$tool->getName()] = $tool->getParameters();
        }
        self::assertSame(['purchase_history', 'search_catalog', 'check_stock'], array_keys($byName));
        self::assertSame([], $byName['purchase_history'] ?? [], 'purchase_history takes no arguments: the customer never comes from the model');

        $search = $byName['search_catalog'];
        self::assertIsArray($search);
        self::assertSame([], $search['required'] ?? [], 'both search filters are optional');
        self::assertContains('v_neck', self::enumOf($search['properties']['cut']));

        $stock = $byName['check_stock'];
        self::assertIsArray($stock);
        self::assertSame(['cut', 'color', 'size'], $stock['required']);
        self::assertSame(['v_neck', 'classic_crew'], self::enumOf($stock['properties']['cut']));
        self::assertSame(['black', 'white', 'navy', 'grey', 'green'], self::enumOf($stock['properties']['color']));
        self::assertSame(['XS', 'S', 'M', 'L', 'XL', 'XXL'], self::enumOf($stock['properties']['size']));
        self::assertSame('The size, from XS to XXL', $stock['properties']['size']['description']);
    }

    /**
     * Sonnet 5.5, not Haiku: in the live check (ticket 05) Haiku 5.5 never mentioned the customer's earlier
     * return. Bedrock rejects `thinking: {type: disabled}` for Sonnet 5.5 and asks for `between_tools`.
     */
    public function testTheAgentRunsOnSonnetWithThinkingBetweenToolsAnExplicitMaxTokensAndItsPromptFile(): void
    {
        $request = $this->firstRequest();

        self::assertStringStartsWith('claude-sonnet-5-5', $request['model']);
        parse_str((string) parse_url($request['model'], \PHP_URL_QUERY), $options);
        self::assertSame(['type' => 'between_tools'], $options['thinking'] ?? null);
        self::assertArrayHasKey('max_tokens', $options);

        $system = (string) $request['input']->getSystemMessage()?->getContent();
        self::assertStringContainsString("# System Prompt\n\nAGENT_ID: shopping_assistant", $system);
        self::assertStringContainsString('check_stock', $system);
        self::assertStringContainsString('purchase_history', $system);
    }

    public function testTheCustomerMemoryProviderPutsTheCustomerProfileInFrontOfTheSystemPrompt(): void
    {
        $system = (string) $this->firstRequest()['input']->getSystemMessage()?->getContent();

        self::assertStringStartsWith('# Conversation Memory', $system, 'added by Symfony AI\'s MemoryInputProcessor');
        self::assertStringContainsString("## Current customer\nName: Maya\nT-shirt size: M\nFit: regular\nStyle preferences: Prefers v-necks.", $system);
        self::assertLessThan(strpos($system, '# System Prompt'), strpos($system, '## Current customer'));
    }

    public function testTheAgentKeepsConversationsInTheShoppingConversationsMessageStore(): void
    {
        self::getContainer()->get(ScriptedModel::class)->replyForAgent('shopping_assistant', 'Which size do you wear?');
        $turn = self::getContainer()->get(ShoppingAssistant::class)->chat('maya', 'Pick me a t-shirt');

        $store = self::getContainer()->get('ai.message_store.cache.shopping_conversations');
        self::assertInstanceOf(MessageStoreInterface::class, $store);
        $stored = $store->load(Uuid::fromString($turn->conversationId));
        self::assertSame(
            ['Pick me a t-shirt', 'Which size do you wear?'],
            array_map(static fn ($message): ?string => $message->asText(), $stored->withoutSystemMessage()->getMessages()),
        );
    }

    /**
     * @return array{model: string, input: \Symfony\AI\Platform\Message\MessageBag, options: array<string, mixed>}
     */
    private function firstRequest(): array
    {
        self::getContainer()->get(ScriptedModel::class)->replyForAgent('shopping_assistant', 'Which size do you wear?');
        self::getContainer()->get(ShoppingAssistant::class)->chat('maya', 'Pick me a t-shirt');

        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);
        $calls = $platform->getCalls();
        self::assertCount(1, $calls);

        return $calls[0];
    }

    /**
     * The enum values of a parameter schema; a nullable enum is an `anyOf` / type list in JSON schema.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<mixed>
     */
    private static function enumOf(array $schema): array
    {
        if (isset($schema['enum']) && \is_array($schema['enum'])) {
            return array_values(array_filter($schema['enum'], static fn (mixed $value): bool => null !== $value));
        }
        foreach ($schema['anyOf'] ?? [] as $option) {
            if (\is_array($option) && isset($option['enum'])) {
                return self::enumOf($option);
            }
        }

        self::fail('No enum in schema: '.json_encode($schema));
    }
}
