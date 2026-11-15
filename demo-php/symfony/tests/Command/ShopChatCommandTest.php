<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\ScriptedModel;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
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
        self::getContainer()->get(ScriptedModel::class)->replyForAgent('shopping_assistant', static fn (): never => throw new \RuntimeException('Bedrock is down.'));

        $tester->execute(['customer' => 'maya', 'message' => 'Pick me a t-shirt']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Bedrock is down.', $tester->getDisplay());
    }

    public function testItReportsAnUnknownCustomerCleanly(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['customer' => 'nobody', 'message' => 'Pick me a t-shirt']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('There is no customer "nobody".', $tester->getDisplay());
    }

    private function commandTester(): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find('app:shop:chat'));
    }
}
