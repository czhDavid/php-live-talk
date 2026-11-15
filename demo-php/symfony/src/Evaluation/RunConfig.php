<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Enum\EvaluationMode;
use App\Moderation\Enum\RuleEngine;

/**
 * The configuration snapshot of an evaluation run, taken when it starts: config.json, and the
 * `config` key of report.json. Resume and replay read it back to run the same examples against
 * the same dataset, corrections, prompts and models.
 */
final readonly class RunConfig
{
    /**
     * @param list<string>                                      $correctedAnswerIds answers whose label a correction changed
     * @param array<string, string>                             $promptHashes       prompt file => sha256
     * @param array<string, array{input: float, output: float}> $prices             USD per million tokens, by model id fragment
     * @param ?string                                           $replayOf           the recorded run a replay re-scores
     * @param RuleEngine                                        $engine             what checked the rules (Claude agents or Laya)
     */
    public function __construct(
        public string $runId,
        public string $startedAt,
        public string $datasetPath,
        public string $datasetHash,
        public int $datasetSize,
        public int $duplicatesDropped,
        public ?string $correctionsPath,
        public ?string $correctionsHash,
        public array $correctedAnswerIds,
        public Selection $selection,
        public array $promptHashes,
        public string $aiConfigHash,
        public EvaluationMode $mode = EvaluationMode::Live,
        public ?string $replayOf = null,
        public array $prices = [],
        public RuleEngine $engine = RuleEngine::Agents,
    ) {
    }

    /**
     * A run's config.json. Runs started before record/replay have no mode, replayOf or prices; runs
     * started before the Laya variant have no engine (they used the Claude rule agents).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws EvaluationException when a required key is missing
     */
    public static function fromArray(array $data): self
    {
        $string = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : throw new EvaluationException(\sprintf('The run configuration has no "%s".', $key));
        $optionalString = static fn (string $key): ?string => \is_string($data[$key] ?? null) ? $data[$key] : null;
        $int = static fn (string $key): int => \is_int($data[$key] ?? null) ? $data[$key] : 0;

        /** @var array<string, string> $promptHashes */
        $promptHashes = \is_array($data['promptHashes'] ?? null) ? array_filter($data['promptHashes'], \is_string(...)) : [];
        /** @var array<string, array{input: float, output: float}> $prices */
        $prices = \is_array($data['prices'] ?? null) ? $data['prices'] : [];

        return new self(
            runId: $string('runId'),
            startedAt: $optionalString('startedAt') ?? '',
            datasetPath: $string('datasetPath'),
            datasetHash: $string('datasetHash'),
            datasetSize: $int('datasetSize'),
            duplicatesDropped: $int('duplicatesDropped'),
            correctionsPath: $optionalString('correctionsPath'),
            correctionsHash: $optionalString('correctionsHash'),
            correctedAnswerIds: array_values(array_filter(\is_array($data['correctedAnswerIds'] ?? null) ? $data['correctedAnswerIds'] : [], \is_string(...))),
            selection: Selection::fromArray(\is_array($data['selection'] ?? null) ? $data['selection'] : []),
            promptHashes: $promptHashes,
            aiConfigHash: $string('aiConfigHash'),
            mode: EvaluationMode::tryFrom($optionalString('mode') ?? '') ?? EvaluationMode::Live,
            replayOf: $optionalString('replayOf'),
            prices: $prices,
            engine: RuleEngine::tryFrom($optionalString('engine') ?? '') ?? RuleEngine::Agents,
        );
    }

    /**
     * The config.json shape.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'runId' => $this->runId,
            'startedAt' => $this->startedAt,
            'datasetPath' => $this->datasetPath,
            'datasetHash' => $this->datasetHash,
            'datasetSize' => $this->datasetSize,
            'duplicatesDropped' => $this->duplicatesDropped,
            'correctionsPath' => $this->correctionsPath,
            'correctionsHash' => $this->correctionsHash,
            'correctedAnswerIds' => $this->correctedAnswerIds,
            'selection' => $this->selection->toArray(),
            'promptHashes' => $this->promptHashes,
            'aiConfigHash' => $this->aiConfigHash,
            'mode' => $this->mode->value,
            'replayOf' => $this->replayOf,
            'prices' => $this->prices,
            'engine' => $this->engine->value,
        ];
    }
}
