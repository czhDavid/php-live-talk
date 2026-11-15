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
use App\Evaluation\Replay\RecordReplayTransport;
use App\Evaluation\Replay\ReplayException;
use App\Moderation\HumanReview\PendingReview;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Moderation\TraceEntry;
use App\Moderation\Verdict;
use Random\Engine\Mt19937;
use Random\Randomizer;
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
    ) {
    }

    /**
     * A live or recording run.
     *
     * @param ?callable(EvaluationRow, string): void $onRow called with each finished row and the run id
     *
     * @throws DatasetException when the dataset or the corrections file is malformed
     */
    public function run(EvaluationRequest $request, ?callable $onRow = null): EvaluationReport
    {
        if (EvaluationMode::Replay === $request->mode) {
            throw new \InvalidArgumentException('A replay starts from a recorded run: use Evaluation::replay().');
        }
        $dataset = $this->loader->load($request->datasetPath, $request->correctionsPath);
        $seed = null !== $request->sample ? ($request->seed ?? random_int(1, 2 ** 31 - 1)) : $request->seed;

        return $this->start($dataset, $request->datasetPath, $request->correctionsPath, $request->limit, $request->sample, $seed, $request->stratify, $request->mode, null, $onRow);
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
        /** @var array{mode?: string, datasetPath: string, correctionsPath: ?string, datasetHash: string, selection: array{limit: ?int, sample: ?int, seed: ?int, stratify?: bool}, promptHashes: array<string, string>, aiConfigHash: string} $recorded */
        if (EvaluationMode::Record->value !== ($recorded['mode'] ?? null)) {
            throw new EvaluationException(\sprintf('Run "%s" was not recorded (mode: %s); only a run started with --record can be replayed.', $recordedRunId, $recorded['mode'] ?? 'live'));
        }
        if ([$recorded['promptHashes'], $recorded['aiConfigHash']] != array_values($this->promptSnapshot())) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": the prompts or ai.yaml changed since it was recorded, so the recorded responses no longer answer the current requests. Record a new run (--record).', $recordedRunId));
        }
        $dataset = $this->loader->load($recorded['datasetPath'], $recorded['correctionsPath']);
        if ($recorded['datasetHash'] !== $dataset->hash) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": the dataset changed since it was recorded. Record a new run (--record).', $recordedRunId));
        }
        $selection = $recorded['selection'];
        $stratify = $selection['stratify'] ?? false;
        [$selected] = self::select($dataset->examples, $selection['sample'], $selection['seed'], $selection['limit'], $stratify);
        $missing = array_diff(
            array_map(static fn (Example $example): string => $example->answerId, $selected),
            array_map(static fn (EvaluationRow $row): string => $row->answerId, $this->reports->rows($recordedRunId)),
        );
        if ([] !== $missing) {
            throw new ReplayException(\sprintf('Cannot replay run "%s": %d selected example(s) were never recorded (the recording was interrupted). Resume it first (--resume=%s).', $recordedRunId, \count($missing), $recordedRunId));
        }

        return $this->start($dataset, $recorded['datasetPath'], $recorded['correctionsPath'], $selection['limit'], $selection['sample'], $selection['seed'], $stratify, EvaluationMode::Replay, $recordedRunId, $onRow);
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
        /** @var array{datasetPath: string, correctionsPath: ?string, datasetHash: string, correctionsHash: ?string, selection: array{limit: ?int, sample: ?int, seed: ?int, stratify?: bool}, promptHashes: array<string, string>, aiConfigHash: string} $config */
        $dataset = $this->loader->load($config['datasetPath'], $config['correctionsPath']);
        $this->assertUnchanged($config, $dataset);

        $done = [];
        foreach ($this->reports->rows($runId) as $row) {
            if (Outcome::Error !== $row->outcome) {
                $done[$row->answerId] = $row;
            }
        }
        $selection = $config['selection'];
        [$examples] = self::select($dataset->examples, $selection['sample'], $selection['seed'], $selection['limit'], $selection['stratify'] ?? false);

        return $this->execute($runId, $this->reports->directory($runId), $config, $examples, $done, $onRow);
    }

    /**
     * @param ?callable(EvaluationRow, string): void $onRow
     */
    private function start(Dataset $dataset, string $datasetPath, ?string $correctionsPath, ?int $limit, ?int $sample, ?int $seed, bool $stratify, EvaluationMode $mode, ?string $replayOf, ?callable $onRow): EvaluationReport
    {
        [$examples, $strata] = self::select($dataset->examples, $sample, $seed, $limit, $stratify);

        $runId = (new \DateTimeImmutable())->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        $config = [
            'runId' => $runId,
            'startedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'datasetPath' => realpath($datasetPath) ?: $datasetPath,
            'datasetHash' => $dataset->hash,
            'datasetSize' => \count($dataset->examples),
            'duplicatesDropped' => $dataset->duplicatesDropped,
            'correctionsPath' => null === $correctionsPath ? null : (realpath($correctionsPath) ?: $correctionsPath),
            'correctionsHash' => $dataset->correctionsHash,
            'correctedAnswerIds' => $dataset->correctedAnswerIds,
            'selection' => ['limit' => $limit, 'sample' => $sample, 'seed' => $seed, 'selected' => \count($examples)]
                + ($stratify ? ['stratify' => true, 'strata' => $strata] : []),
            ...$this->promptSnapshot(),
            'mode' => $mode->value,
            'replayOf' => $replayOf,
            'prices' => $this->prices->all(),
        ];
        $directory = $this->reports->create($runId, $config);

        return $this->execute($runId, $directory, $config, $examples, [], $onRow);
    }

    /**
     * @param array<string, mixed>                   $config
     * @param list<Example>                          $examples
     * @param array<string, EvaluationRow>           $done     by answer id
     * @param ?callable(EvaluationRow, string): void $onRow
     */
    private function execute(string $runId, string $directory, array $config, array $examples, array $done, ?callable $onRow): EvaluationReport
    {
        $mode = EvaluationMode::tryFrom(\is_string($config['mode'] ?? null) ? $config['mode'] : '') ?? EvaluationMode::Live;
        $cassettes = match ($mode) {
            EvaluationMode::Record => $directory.'/'.self::CASSETTES,
            EvaluationMode::Replay => $this->reports->directory(\is_string($config['replayOf'] ?? null) ? $config['replayOf'] : throw new EvaluationException(\sprintf('Replay run "%s" names no recorded run.', $runId))).'/'.self::CASSETTES,
            EvaluationMode::Live => null,
        };
        $moderator = $this->moderators->create();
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
     * models it ran with.
     *
     * @return array{promptHashes: array<string, string>, aiConfigHash: string}
     */
    private function promptSnapshot(): array
    {
        $hashes = [];
        foreach (glob($this->promptsDir.'/*.md') ?: [] as $file) {
            $hashes[basename($file)] = (string) hash_file('sha256', $file);
        }
        uksort($hashes, strnatcmp(...));

        return ['promptHashes' => $hashes, 'aiConfigHash' => (string) hash_file('sha256', $this->aiConfigFile)];
    }

    /**
     * @param array{datasetHash: string, correctionsHash: ?string, promptHashes: array<string, string>, aiConfigHash: string} $config
     */
    private function assertUnchanged(array $config, Dataset $dataset): void
    {
        $changed = array_keys(array_filter([
            'the dataset' => $config['datasetHash'] !== $dataset->hash,
            'the label corrections' => $config['correctionsHash'] !== $dataset->correctionsHash,
            'the prompts or ai.yaml' => [$config['promptHashes'], $config['aiConfigHash']] != array_values($this->promptSnapshot()),
        ]));
        if ([] !== $changed) {
            throw new EvaluationException(\sprintf('Cannot resume: %s changed since the run started. Start a new run instead.', implode(', ', $changed)));
        }
    }

    /**
     * A seeded sample (per human verdict when stratified), then the limit. Both keep dataset order.
     *
     * @param list<Example> $examples
     *
     * @return array{list<Example>, array<string, int>} the selection, and the sample size per human verdict when stratified
     */
    private static function select(array $examples, ?int $sample, ?int $seed, ?int $limit, bool $stratify = false): array
    {
        $strata = [];
        if ([] !== $examples && null !== $sample && $sample > 0 && $sample < \count($examples)) {
            $randomizer = new Randomizer(new Mt19937($seed));
            if ($stratify) {
                $byVerdict = [];
                foreach ($examples as $key => $example) {
                    $byVerdict[$example->humanVerdict->value][$key] = $example;
                }
                ksort($byVerdict);
                $strata = self::allocate(array_map(\count(...), $byVerdict), $sample);
                $keys = [];
                foreach ($byVerdict as $verdict => $stratum) {
                    if ($strata[$verdict] > 0) {
                        $keys = [...$keys, ...$randomizer->pickArrayKeys($stratum, $strata[$verdict])];
                    }
                }
            } else {
                // Keys come back in dataset order, so the sample keeps the file's order.
                $keys = $randomizer->pickArrayKeys($examples, $sample);
            }
            $examples = array_values(array_intersect_key($examples, array_flip($keys)));
        }

        return [null === $limit ? $examples : \array_slice($examples, 0, $limit), $strata];
    }

    /**
     * Proportional allocation with largest remainders, so the sizes add up to the sample.
     *
     * @param array<string, int> $sizes stratum => examples in it
     *
     * @return array<string, int> stratum => examples to draw from it
     */
    private static function allocate(array $sizes, int $sample): array
    {
        $total = array_sum($sizes);
        $quotas = array_map(static fn (int $size): float => $sample * $size / $total, $sizes);
        $allocation = array_map(static fn (float $quota): int => (int) floor($quota), $quotas);
        $remainders = array_map(static fn (float $quota, int $whole): float => $quota - $whole, $quotas, $allocation);
        $remainders = array_combine(array_keys($quotas), $remainders);
        arsort($remainders);
        foreach (\array_slice(array_keys($remainders), 0, $sample - array_sum($allocation)) as $stratum) {
            ++$allocation[$stratum];
        }

        return $allocation;
    }
}
