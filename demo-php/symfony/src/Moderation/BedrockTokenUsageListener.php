<?php

declare(strict_types=1);

namespace App\Moderation;

use Symfony\AI\Platform\Bridge\Anthropic\TokenUsageExtractor;
use Symfony\AI\Platform\Bridge\Bedrock\RawBedrockResult;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Fills a Symfony AI gap: on the Bedrock `invoke_model` path, ClaudeResultConverter has no token
 * usage extractor (1.0.0-BETA1), so results carry no `token_usage` metadata. The raw Bedrock body
 * is the Anthropic Messages format, so the Anthropic bridge's own extractor reads it.
 * Remove this listener once the Bedrock bridge extracts token usage itself.
 */
#[AsEventListener]
final readonly class BedrockTokenUsageListener
{
    public function __invoke(ResultConvertedEvent $event): void
    {
        $result = $event->getResult();
        $raw = $result->getRawResult();

        if (!$raw instanceof RawBedrockResult || $result->getMetadata()->has('token_usage')) {
            return;
        }

        if (null !== $tokenUsage = (new TokenUsageExtractor())->extract($raw, $event->getOptions())) {
            $result->getMetadata()->add('token_usage', $tokenUsage);
        }
    }
}
