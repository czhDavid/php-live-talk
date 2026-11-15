<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Test-env decorator of the Bedrock platform. By default every call goes to the mock platform
 * (ScriptedModel). A test that needs the real HTTP path (record/replay) switches to the real
 * Symfony AI Bedrock platform, whose async-aws client talks to FakeBedrock through the app's
 * RecordReplayTransport.
 */
final class SwitchablePlatform implements PlatformInterface
{
    private bool $bedrock = false;

    public function __construct(
        private readonly PlatformInterface $mock,
        private readonly PlatformInterface $realBedrock,
    ) {
    }

    public function useRealBedrock(): void
    {
        $this->bedrock = true;
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->current()->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->current()->getModelCatalog();
    }

    private function current(): PlatformInterface
    {
        return $this->bedrock ? $this->realBedrock : $this->mock;
    }
}
