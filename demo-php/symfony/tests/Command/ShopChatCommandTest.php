<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\AI\Platform\Exception\ServerException;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ShopChatCommandTest extends KernelTestCase
{
    public function testItPrintsEachToolCallWithItsResultAndTheReply(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyInSequenceForAgent(
            'shopping_assistant',
            new ToolCallResult([new ToolCall('toolu_1', 'check_stock', ['cut' => 'v_neck', 'color' => 'green', 'size' => 'M'])]),
            new ToolCallResult([new ToolCall('toolu_2', 'check_stock', ['cut' => 'v_neck', 'color' => 'navy', 'size' => 'XXXL'])]),
            'The green v-neck is sold out in M; try the navy one.',
        );

        $tester->execute(['customer' => 'maya', 'message' => 'Pick me a v-neck t-shirt in M']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Tool calls (2)', $display);
        self::assertStringContainsString('1. check_stock({"cut":"v_neck","color":"green","size":"M"})', $display);
        self::assertStringContainsString('"in_stock":false,"quantity_left":0', $display);
        self::assertStringContainsString('2. check_stock({"cut":"v_neck","color":"navy","size":"XXXL"})', $display);
        self::assertStringContainsString('✗ Invalid value for parameter "size"', $display);
        self::assertStringContainsString('The green v-neck is sold out in M; try the navy one.', $display);
    }

    public function testItFailsWithTheErrorWhenTheAssistantFails(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyForAgent('shopping_assistant', static fn (): never => throw new ServerException(errorMessage: 'Bedrock is down.'));

        $tester->execute(['customer' => 'maya', 'message' => 'Pick me a t-shirt']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Bedrock is down.', $tester->getDisplay());
    }

    public function testItReportsAnExpiredConversationCleanly(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['customer' => 'maya', 'message' => 'Something brighter?', '--conversation' => '019a8b2e-0000-7000-8000-000000000000']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('has expired', $tester->getDisplay());
    }

    public function testItReportsAnUnknownCustomerCleanly(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['customer' => 'nobody', 'message' => 'Pick me a t-shirt']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('There is no customer "nobody".', $tester->getDisplay());
    }

    public function testItPrintsTheConversationIdAndContinuesThatConversationWithTheConversationOption(): void
    {
        $tester = $this->commandTester();
        self::getContainer()->get(ScriptedModel::class)->replyInSequenceForAgent(
            'shopping_assistant',
            'The navy v-neck is a classic.',
            'The white v-neck is brighter.',
        );

        $tester->execute(['customer' => 'maya', 'message' => 'Pick me a v-neck t-shirt']);
        $tester->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/Conversation: (\S+)/', $tester->getDisplay(), $match), $tester->getDisplay());
        $conversationId = $match[1];
        self::assertStringContainsString('--conversation='.$conversationId, $tester->getDisplay());

        $tester->execute(['customer' => 'maya', 'message' => 'Something brighter?', '--conversation' => $conversationId]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('The white v-neck is brighter.', $tester->getDisplay());
        self::assertStringContainsString('Conversation: '.$conversationId, $tester->getDisplay());
        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);
        $secondRequest = $platform->getCalls()[1]['input'];
        self::assertInstanceOf(MessageBag::class, $secondRequest);
        self::assertCount(3, $secondRequest->withoutSystemMessage(), 'the earlier exchange and the follow-up');
    }

    public function testItFailsOnAMalformedConversationId(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['customer' => 'maya', 'message' => 'Something brighter?', '--conversation' => 'nope']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('"nope" is not a conversation id.', $tester->getDisplay());
    }

    private function commandTester(): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find('app:shop:chat'));
    }
}
