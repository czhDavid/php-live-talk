<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * The "live" Bedrock endpoint in the test env: the HTTP client behind RecordReplayTransport.
 * It answers InvokeModel requests in the Anthropic Messages format from ScriptedModel's replies
 * and counts every request, so a test can prove that a replay made no live calls.
 */
final class FakeBedrock implements HttpClientInterface
{
    private readonly MockHttpClient $client;
    private int $requests = 0;

    public function __construct(private readonly ScriptedModel $model)
    {
        $this->client = new MockHttpClient($this->respond(...));
    }

    public function requestCount(): int
    {
        return $this->requests;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return $this;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        ++$this->requests;
        if (1 !== preg_match('#/model/([^/]+)/invoke#', rawurldecode($url), $match)) {
            throw new \LogicException(\sprintf('FakeBedrock only answers InvokeModel, got %s %s.', $method, $url));
        }
        $modelId = $match[1];
        $body = json_decode(\is_string($options['body'] ?? null) ? $options['body'] : '{}', true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($body));

        $result = ($this->model)(new Model($modelId), $body, $body);
        $content = match (true) {
            $result instanceof TextResult => [['type' => 'text', 'text' => $result->getContent()]],
            $result instanceof ToolCallResult => array_map(static fn ($call): array => ['type' => 'tool_use', 'id' => $call->getId(), 'name' => $call->getName(), 'input' => $call->getArguments()], $result->getContent()),
            default => throw new \LogicException(\sprintf('FakeBedrock can\'t encode a %s.', $result::class)),
        };
        $usage = $result->getMetadata()->get('token_usage');

        return new MockResponse(json_encode([
            'id' => 'msg_fake',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $modelId,
            'content' => $content,
            'stop_reason' => $result instanceof ToolCallResult ? 'tool_use' : 'end_turn',
            'usage' => [
                'input_tokens' => $usage instanceof TokenUsage ? $usage->getPromptTokens() : 0,
                'output_tokens' => $usage instanceof TokenUsage ? $usage->getCompletionTokens() : 0,
            ],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
    }
}
