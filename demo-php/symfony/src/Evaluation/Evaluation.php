<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Cost\ModelPrices;
use App\Evaluation\Cost\RunCost;
use App\Evaluation\Cost\RunLatency;
use App\Evaluation\Dataset\Dataset;
use App\Evaluation\Dataset\DatasetException;
use App\Evaluation\Dataset\DatasetLoader;
use App\Evaluation\Dataset\Example;
use App\Evaluation\Enum\EvaluationMode;
use App\Evaluation\Enum\Outcome;
use App\Evaluation\Replay\RecordReplayTransport;
use App\Evaluation\Replay\ReplayException;
use App\Moderation\Enum\RuleEngine;
use App\Moderation\HumanReview\PendingReview;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Moderation\TraceEntry;
use App\Moderation\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Runs the moderation pipeline over a human-moderated dataset and scores it against the labels.
 *
 * Fills a Symfony AI gap: Symfony AI 1.0.0-BETA1 has recording/replay and token metadata, but no
 * dataset runner, scorer or metrics. This is the thinnest runner on top of ReviewModerator:
 * each example goes through ReviewModerator::moderate() (with in-memory human-review storage, so
 * no real pending reviews are created), each finished example is appended to the run's report,
 * and an interrupted run resumes from the rows already written.
 *
 * A recording run writes one Symfony AI HttpCassette per example (`<run dir>/cassettes/<answer
 * id>.json`, under git-ignored `var/`: cassettes hold the review texts); a replay run re-scores a
 * recorded run from them with no model calls (see RecordReplayTransport).
 */
final readonly class Evaluation
{
    private const string CASSETTES = 'cassettes';

    public function __construct(
        private DatasetLoader $loader,
        private IsolatedModeratorFactory $moderators,
        private ReportStore $reports,
        private NormalizerInterface $normalizer,
        private RecordReplayTransport $transport,
        private ModelPrices $prices,
        #[Autowire('%kernel.project_dir%/config/prompts')]
        private string $promptsDir,
        #[Autowire('%kernel.project_dir%/config/packages/ai.yaml')]
        private string $aiConfigFile,
        #[Autowire('%kernel.project_dir%/config/laya.yaml')]
        private string $layaConfigFile,
    ) {
    }

    /**
     * A live or recording run.
     *
     * @param ?callable(EvaluationRow, string): void $onRow called with each finished row and the run id
     *
     * @throws DatasetException    when the dataset or the corrections file is malformed
     * @throws EvaluationException when a Laya run asks to be recorded
     */
    public function run(EvaluationRequest $request, ?callable $onRow = null): EvaluationReport
    {
        if (EvaluationMode::Replay === $request->mode) {
            throw new \InvalidArgumentException('A replay starts from a recorded run: use Evaluation::replay().');
        }
        if (EvaluationMode::Record === $request->mode && RuleEngine::Laya === $request->engine) {
            // The cassettes record the Bedrock transport only; a replay would still call Ollama live.
            throw new EvaluationException('A Laya run cannot be recorded: the cassettes hold only the Claude (Bedrock) calls, so a replay would still call Ollama. Run it live.');
        }
        $dataset = $this->loader->load($request->datasetPath, $request->correctionsPath);

        return $this->start($dataset, $request->datasetPath, $request->correctionsPath, $request->selection->withSeedForSample(), $request->mode, $request->engine, null, $onRow);
    }

    /**
     * Re-scores a recorded run from its cassettes as a new run, with no model calls. The examples
     * are the recorded run's; the label corrections are re-read, so corrected labels re-score.
     *
     * @param ?callable(EvaluationRow, string): void $onRow called with each finished row and the run id
     *
     * @throws ReplayException     when the prompts, ai.yaml or the dataset changed since the recording, the recording is
     *                             incomplete, or a request differs from the recorded one
     * @throws EvaluationException when the run is unknown or wasn't recorded
     */
    public function replay(string $recordedRunId, ?callable $onRow = null): EvaluationReport
    {
        $recorded = $this->reports->config($recordedRunId);
        if (EvaluationMode::Record !== $recorded->mode) {
            throw new EvaluationException(\sprintf('Run "%s" was not recorded (mode: %s); only a run started with --record can be replayed.', $recordedRunId, $recorded->mode->value));
        }
        if ([$recorded->promptHashes, $recorded->aiConfigHash] != array_values($this->promptSnapshot($recorded->engine))) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": the prompts or ai.yaml changed since it was recorded, so the recorded responses no longer answer the current requests. Record a new run (--record).', $recordedRunId));
        }
        $dataset = $this->loader->load($recorded->datasetPath, $recorded->correctionsPath);
        if ($recorded->datasetHash !== $dataset->hash) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": the dataset changed since it was recorded. Record a new run (--record).', $recordedRunId));
        }
        [$selected] = Sampler::draw($dataset->examples, $recorded->selection);
        $missing = array_diff(
            array_map(static fn (Example $example): string => $example->answerId, $selected),
            array_map(static fn (EvaluationRow $row): string => $row->answerId, $this->reports->rows($recordedRunId)),
        );
        if ([] !== $missing) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": %d selected example(s) were never recorded (the recording was interrupted). Resume it first (--resume=%s).', $recordedRunId, \count($missing), $recordedRunId));
        }

        return $this->start($dataset, $recorded->datasetPath, $recorded->correctionsPath, $recorded->selection, EvaluationMode::Replay, $recorded->engine, $recordedRunId, $onRow);
    }

    /**
     * Continues a run from the rows already written, in the mode it started with. Rows that ended
     * in an error run again.
     *
     * @param ?callable(EvaluationRow, string): void $onRow called with each newly finished row and the run id
     *
     * @throws EvaluationException when the run is unknown, or its dataset or prompts have changed since it started
     */
    public function resume(string $runId, ?callable $onRow = null): EvaluationReport
    {
        $config = $this->reports->config($runId);
        $dataset = $this->loader->load($config->datasetPath, $config->correctionsPath);
        $this->assertUnchanged($config, $dataset);

        $done = [];
        foreach ($this->reports->rows($runId) as $row) {
            if (Outcome::Error !== $row->outcome) {
                $done[$row->answerId] = $row;
            }
        }
        [$examples] = Sampler::draw($dataset->examples, $config->selection);

        return $this->execute($this->reports->directory($runId), $config, $examples, $done, $onRow);
    }

    /**
     * @param ?callable(EvaluationRow, string): void $onRow
     */
    private function start(Dataset $dataset, string $datasetPath, ?string $correctionsPath, Selection $selection, EvaluationMode $mode, RuleEngine $engine, ?string $replayOf, ?callable $onRow): EvaluationReport
    {
        [$examples, $selection] = Sampler::draw($dataset->examples, $selection);

        $runId = (new \DateTimeImmutable())->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        $snapshot = $this->promptSnapshot($engine);
        $config = new RunConfig(
            runId: $runId,
            startedAt: (new \DateTimeImmutable())->format(\DATE_ATOM),
            datasetPath: realpath($datasetPath) ?: $datasetPath,
            datasetHash: $dataset->hash,
            datasetSize: \count($dataset->examples),
            duplicatesDropped: $dataset->duplicatesDropped,
            correctionsPath: null === $correctionsPath ? null : (realpath($correctionsPath) ?: $correctionsPath),
            correctionsHash: $dataset->correctionsHash,
            correctedAnswerIds: $dataset->correctedAnswerIds,
            selection: $selection,
            promptHashes: $snapshot['promptHashes'],
            aiConfigHash: $snapshot['aiConfigHash'],
            mode: $mode,
            replayOf: $replayOf,
            prices: $this->prices->all(),
            engine: $engine,
        );
        $directory = $this->reports->create($config);

        return $this->execute($directory, $config, $examples, [], $onRow);
    }

    /**
     * @param list<Example>                          $examples
     * @param array<string, EvaluationRow>           $done     by answer id
     * @param ?callable(EvaluationRow, string): void $onRow
     */
    private function execute(string $directory, RunConfig $config, array $examples, array $done, ?callable $onRow): EvaluationReport
    {
        $runId = $config->runId;
        $mode = $config->mode;
        $cassettes = match ($mode) {
            EvaluationMode::Record => $directory.'/'.self::CASSETTES,
            EvaluationMode::Replay => $this->reports->directory($config->replayOf ?? throw new EvaluationException(\sprintf('Replay run "%s" names no recorded run.', $runId))).'/'.self::CASSETTES,
            EvaluationMode::Live => null,
        };
        $moderator = $this->moderators->create($config->engine);
        $rows = [];
        $models = [];

        try {
            foreach ($examples as $example) {
                $row = $done[$example->answerId] ?? null;
                if (null === $row) {
                    match ($mode) {
                        EvaluationMode::Record => $this->transport->record($cassettes.'/'.$example->answerId.'.json'),
                        EvaluationMode::Replay => $this->transport->replay($cassettes.'/'.$example->answerId.'.json'),
                        EvaluationMode::Live => $this->transport->live(),
                    };
                    $row = $this->moderate($moderator, $example);
                    $this->reports->appendRow($runId, $row);
                    if (null !== $onRow) {
                        $onRow($row, $runId);
                    }
                }
                $rows[] = $row;

                foreach ($row->trace as $stage) {
                    $name = $stage['stage'] ?? null;
                    $model = $stage['model'] ?? null;
                    if (\is_string($name) && \is_string($model) && !\in_array($model, $models[$name] ?? [], true)) {
                        $models[$name][] = $model;
                    }
                }
            }
        } finally {
            $this->transport->live();
        }

        $report = new EvaluationReport(
            $runId,
            $directory,
            $config,
            EvaluationMetrics::fromRows($rows),
            $rows,
            $models,
            correctionCandidates: CorrectionCandidates::fromRows($rows),
            cost: RunCost::fromRows($rows, $this->prices),
            latency: RunLatency::fromRows($rows),
        );
        $this->reports->writeReport($report);

        return $report;
    }

    private function moderate(ReviewModerator $moderator, Example $example): EvaluationRow
    {
        $start = hrtime(true);
        $error = null;
        try {
            $outcome = $moderator->moderate($example->text);
        } catch (ModerationException $e) {
            // A replay that can't be served stops the run rather than scoring an error row.
            for ($cause = $e; null !== $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof ReplayException) {
                    throw new ReplayException(\sprintf('Replay refused at answer %s: %s', $example->answerId, $cause->getMessage()), previous: $e);
                }
            }
            $outcome = null;
            $error = $e->getMessage();
        }
        $durationMs = (hrtime(true) - $start) / 1e6;

        $trace = match (true) {
            $outcome instanceof Verdict, $outcome instanceof PendingReview => $outcome->trace,
            default => [],
        };
        $stages = array_map($this->traceStage(...), $trace);

        return new EvaluationRow(
            answerId: $example->answerId,
            reviewId: $example->reviewId,
            questionId: $example->questionId,
            text: $example->text,
            answeredAt: $example->answeredAt,
            humanVerdict: $example->humanVerdict,
            originalHumanVerdict: $example->originalHumanVerdict,
            labelCorrected: $example->labelCorrected,
            labelRules: $example->labelRules,
            outcome: match (true) {
                $outcome instanceof Verdict => Outcome::from($outcome->decision->value),
                $outcome instanceof PendingReview => Outcome::Escalated,
                default => Outcome::Error,
            },
            pipelineDecision: match (true) {
                $outcome instanceof Verdict => $outcome->decision,
                $outcome instanceof PendingReview => $outcome->provisionalDecision,
                default => null,
            },
            decidedBy: $outcome instanceof Verdict ? $outcome->decidedBy->value : null,
            escalationReason: $outcome instanceof PendingReview ? $outcome->reason->value : null,
            violatedRules: null === $outcome ? [] : array_map(static fn ($violation): string => $violation->ruleId, $outcome->violations),
            borderlineRules: null === $outcome ? [] : array_map(static fn ($rule): string => $rule->ruleId, $outcome->borderline),
            promptTokens: array_sum(array_map(static fn (TraceEntry $entry): int => $entry->tokenUsage?->getPromptTokens() ?? 0, $trace)),
            completionTokens: array_sum(array_map(static fn (TraceEntry $entry): int => $entry->tokenUsage?->getCompletionTokens() ?? 0, $trace)),
            durationMs: $durationMs,
            trace: $stages,
            error: $error,
            costUsd: $this->prices->costOfTrace($stages),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function traceStage(TraceEntry $entry): array
    {
        return [
            'stage' => $entry->stage,
            'decision' => $entry->decision,
            'durationMs' => $entry->durationMs,
            'promptTokens' => $entry->tokenUsage?->getPromptTokens(),
            'completionTokens' => $entry->tokenUsage?->getCompletionTokens(),
            'model' => $entry->tokenUsage?->getModel(),
            'output' => $this->normalizer->normalize($entry->output),
        ];
    }

    /**
     * Prompt-file and ai.yaml hashes: a run's numbers only mean something for the prompts and
     * models it ran with. A Laya run also hashes laya.yaml (its questions and thresholds).
     *
     * @return array{promptHashes: array<string, string>, aiConfigHash: string}
     */
    private function promptSnapshot(RuleEngine $engine): array
    {
        $hashes = [];
        foreach (glob($this->promptsDir.'/*.md') ?: [] as $file) {
            $hashes[basename($file)] = (string) hash_file('sha256', $file);
        }
        uksort($hashes, strnatcmp(...));
        if (RuleEngine::Laya === $engine) {
            $hashes[basename($this->layaConfigFile)] = (string) hash_file('sha256', $this->layaConfigFile);
        }

        return ['promptHashes' => $hashes, 'aiConfigHash' => (string) hash_file('sha256', $this->aiConfigFile)];
    }

    private function assertUnchanged(RunConfig $config, Dataset $dataset): void
    {
        $changed = array_keys(array_filter([
            'the dataset' => $config->datasetHash !== $dataset->hash,
            'the label corrections' => $config->correctionsHash !== $dataset->correctionsHash,
            'the prompts, ai.yaml or laya.yaml' => [$config->promptHashes, $config->aiConfigHash] != array_values($this->promptSnapshot($config->engine)),
        ]));
        if ([] !== $changed) {
            throw new EvaluationException(\sprintf('Cannot resume: %s changed since the run started. Start a new run instead.', implode(', ', $changed)));
        }
    }
}
