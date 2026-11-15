<?php

declare(strict_types=1);

namespace App\Tests\Evaluation;

use App\Evaluation\Enum\EvaluationMode;
use App\Evaluation\Evaluation;
use App\Evaluation\EvaluationReport;
use App\Evaluation\EvaluationRequest;
use App\Evaluation\EvaluationRow;
use App\Evaluation\Replay\ReplayException;
use App\Evaluation\Selection;
use App\Tests\Support\FakeBedrock;
use App\Tests\Support\ScriptedModel;
use App\Tests\Support\SwitchablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Record and replay through the real Symfony AI Bedrock platform: the app's async-aws client
 * over RecordReplayTransport, with FakeBedrock (scripted Anthropic replies) as the live endpoint.
 */
final class RecordReplayTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/evaluation';

    protected function setUp(): void
    {
        self::bootKernel();
        (new Filesystem())->remove(self::getContainer()->getParameter('app.evaluation.reports_dir'));
        self::getContainer()->get(SwitchablePlatform::class)->useRealBedrock();
        $model = self::getContainer()->get(ScriptedModel::class);
        $model->replyClearForUnscriptedRules();
        $model->replyForRule('rule_7', static fn (string $review): string => str_contains($review, '45 000 Kč')
            ? '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Salary."}'
            : '{"ruleId": "rule_7", "outcome": "clear", "evidence": "", "reason": "Nothing found."}');
    }

    public function testAReplayReScoresARecordedRunWithoutAnyLiveCall(): void
    {
        $recorded = $this->evaluation()->run($this->request(limit: 4, mode: EvaluationMode::Record));
        $liveCalls = $this->fakeBedrock()->requestCount();
        self::assertGreaterThan(0, $liveCalls);
        self::assertFileExists($recorded->directory.'/cassettes/1001.json');

        $replayed = $this->evaluation()->replay($recorded->runId);

        self::assertSame($liveCalls, $this->fakeBedrock()->requestCount(), 'The replay made live calls.');
        self::assertNotSame($recorded->runId, $replayed->runId);
        self::assertSame(EvaluationMode::Replay, $replayed->config->mode);
        self::assertSame($recorded->runId, $replayed->config->replayOf);
        self::assertSame($this->outcomes($recorded), $this->outcomes($replayed));
        self::assertSame('rejected', $this->outcomes($replayed)['1004']);
        self::assertSame($recorded->cost?->promptTokens, $replayed->cost?->promptTokens);
        self::assertSame($recorded->cost?->estimatedCostUsd, $replayed->cost?->estimatedCostUsd);
        // The model ids come from the Bedrock URL and are priced from configuration.
        self::assertSame([], $replayed->cost?->unpricedModels);
        self::assertGreaterThan(0.0, $replayed->cost?->estimatedCostUsd);
    }

    public function testAReplayIsRefusedWhenThePromptsChangedSinceTheRecording(): void
    {
        $recorded = $this->evaluation()->run($this->request(limit: 1, mode: EvaluationMode::Record));
        $configFile = $recorded->directory.'/config.json';
        $config = json_decode((string) file_get_contents($configFile), true, flags: \JSON_THROW_ON_ERROR);
        $config['promptHashes']['rule_7.md'] = 'hash of an older prompt';
        file_put_contents($configFile, json_encode($config, \JSON_THROW_ON_ERROR));

        $this->expectException(ReplayException::class);
        $this->expectExceptionMessage('the prompts or ai.yaml changed since it was recorded');

        $this->evaluation()->replay($recorded->runId);
    }

    public function testAReplayStopsLoudlyWhenARequestDiffersFromTheRecordedOne(): void
    {
        $recorded = $this->evaluation()->run($this->request(limit: 1, mode: EvaluationMode::Record));
        $cassetteFile = $recorded->directory.'/cassettes/1001.json';
        $cassette = (string) file_get_contents($cassetteFile);
        file_put_contents($cassetteFile, preg_replace('/"signature_v2": ?"[0-9a-f]+"/', '"signature_v2": "0000"', $cassette, 1));
        $liveCalls = $this->fakeBedrock()->requestCount();

        try {
            $this->evaluation()->replay($recorded->runId);
            self::fail('The replay should have been refused.');
        } catch (ReplayException $e) {
            self::assertStringContainsString('Replay refused at answer 1001', $e->getMessage());
            self::assertStringContainsString('does not match the recorded request', $e->getMessage());
        }
        self::assertSame($liveCalls, $this->fakeBedrock()->requestCount());
    }

    public function testAStratifiedSampleReplaysTheSameExamples(): void
    {
        $recorded = $this->evaluation()->run($this->request(sample: 4, seed: 7, stratify: true, mode: EvaluationMode::Record));
        $liveCalls = $this->fakeBedrock()->requestCount();

        $replayed = $this->evaluation()->replay($recorded->runId);

        self::assertSame(array_keys($this->outcomes($recorded)), array_keys($this->outcomes($replayed)));
        self::assertEquals($recorded->config->selection, $replayed->config->selection);
        self::assertSame($liveCalls, $this->fakeBedrock()->requestCount());
    }

    private function request(?int $limit = null, ?int $sample = null, ?int $seed = null, bool $stratify = false, EvaluationMode $mode = EvaluationMode::Live): EvaluationRequest
    {
        return new EvaluationRequest(self::FIXTURES.'/answers.csv', self::FIXTURES.'/label-corrections.csv', new Selection($limit, $sample, $seed, $stratify), $mode);
    }

    /**
     * @return array<string, string> answer id => outcome
     */
    private function outcomes(EvaluationReport $report): array
    {
        return array_combine(
            array_map(static fn (EvaluationRow $row): string => $row->answerId, $report->rows),
            array_map(static fn (EvaluationRow $row): string => $row->outcome->value, $report->rows),
        );
    }

    private function evaluation(): Evaluation
    {
        return self::getContainer()->get(Evaluation::class);
    }

    private function fakeBedrock(): FakeBedrock
    {
        return self::getContainer()->get(FakeBedrock::class);
    }
}
