<?php

declare(strict_types=1);

namespace App\Tests\Moderation;

use AsyncAws\BedrockRuntime\Result\InvokeModelResponse;
use AsyncAws\Core\Test\ResultMockFactory;
use Symfony\AI\Platform\Bridge\Bedrock\RawBedrockResult;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BedrockTokenUsageListenerTest extends KernelTestCase
{
    public function testTokenUsageIsReadFromABedrockInvokeModelReply(): void
    {
        $result = new TextResult('{"ruleId": "rule_7"}');
        $result->setRawResult(new RawBedrockResult(ResultMockFactory::create(InvokeModelResponse::class, [
            'body' => '{"model": "claude-haiku-5-5", "usage": {"input_tokens": 812, "output_tokens": 41}, "content": []}',
        ])));

        self::getContainer()->get('event_dispatcher')->dispatch(new ResultConvertedEvent(new Model('claude-haiku-5-5'), $result));

        $tokenUsage = $result->getMetadata()->get('token_usage');
        self::assertInstanceOf(TokenUsageInterface::class, $tokenUsage);
        self::assertSame(812, $tokenUsage->getPromptTokens());
        self::assertSame(41, $tokenUsage->getCompletionTokens());
    }
}
