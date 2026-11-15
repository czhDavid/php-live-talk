<?php

declare(strict_types=1);

namespace App\Evaluation\Replay;

use AsyncAws\Core\Configuration;
use AsyncAws\Core\Credentials\CacheProvider;
use AsyncAws\Core\Credentials\ChainProvider;
use AsyncAws\Core\Credentials\CredentialProvider;
use AsyncAws\Core\Credentials\Credentials;
use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\RuntimeException as PlatformRuntimeException;
use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
use Symfony\AI\Platform\Test\Replay\HttpCassette;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The HTTP transport and credential provider of the app's async-aws BedrockRuntimeClient (the
 * Bedrock platform's `bedrock_runtime_client`), switchable per evaluation example between live
 * calls, recording to a cassette and replaying one. Recording and replay are Symfony AI's
 * CassetteHttpClient / HttpCassette (raw HTTP, so thinking, structured output, validation and
 * token usage behave exactly as live; replay asserts each request matches the recorded one).
 *
 * Fills a Symfony AI gap: the cassette client is fixed to one cassette file at construction and
 * the Bedrock platform service is built once, so per-example cassettes (needed for resume) need
 * this switch. Symfony AI's result-level RecordingProvider doesn't fit at all: it can't record
 * thinking replies, matches by order only and replays structured output as stdClass.
 *
 * Live (the default, and what the web app always uses) behaves like async-aws' own default
 * client: the HTTP client wrapped in RetryableHttpClient with AwsRetryStrategy, and the default
 * credential chain. Replay signs nothing (no credentials, so an IMDS probe can't consume a
 * cassette interaction) and has no live client to fall back to.
 */
final class RecordReplayTransport implements HttpClientInterface, CredentialProvider, ResetInterface
{
    private readonly HttpClientInterface $live;
    private readonly CredentialProvider $liveCredentials;
    private ?CassetteHttpClient $cassette = null;
    private bool $replaying = false;

    public function __construct(HttpClientInterface $httpClient, ?LoggerInterface $logger = null)
    {
        $this->live = new RetryableHttpClient($httpClient, new AwsRetryStrategy(), 3, $logger);
        $this->liveCredentials = new CacheProvider(ChainProvider::createDefaultChain($httpClient, $logger));
    }

    /**
     * Calls go live and are written to a fresh cassette at $path (an existing one is replaced).
     */
    public function record(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
        $this->cassette = new CassetteHttpClient(new HttpCassette($path), $this->live, true);
        $this->replaying = false;
    }

    /**
     * Calls are answered from the cassette at $path; nothing goes live. A missing cassette means
     * the recording made no calls (HttpCassette writes nothing then), so any call fails.
     */
    public function replay(string $path): void
    {
        $this->cassette = new CassetteHttpClient(new HttpCassette($path), null, false);
        $this->replaying = true;
    }

    public function live(): void
    {
        $this->cassette = null;
        $this->replaying = false;
    }

    public function reset(): void
    {
        $this->live();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws ReplayException when replaying and the request differs from the recorded one, or the cassette is exhausted
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (null === $this->cassette) {
            return $this->live->request($method, $url, $options);
        }
        if (!$this->replaying) {
            return $this->cassette->request($method, $url, $options);
        }

        try {
            return $this->cassette->request($method, $url, $options);
        } catch (PlatformRuntimeException $e) {
            throw new ReplayException($e->getMessage(), previous: $e);
        }
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return ($this->cassette ?? $this->live)->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        // The mode is shared state of this one service; async-aws never calls withOptions().
        return $this;
    }

    public function getCredentials(Configuration $configuration): ?Credentials
    {
        return $this->replaying ? null : $this->liveCredentials->getCredentials($configuration);
    }
}
