<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Which examples of the dataset a run evaluates: a seeded sample (per human verdict when
 * stratified), then the first `limit` of what remains, both in dataset order. Once the examples
 * are drawn (Sampler), it also records how many were selected and the sample size per stratum.
 */
final readonly class Selection
{
    /**
     * @param ?int               $limit    only the first N examples
     * @param ?int               $sample   a random sample of N examples
     * @param ?int               $seed     the sample's seed
     * @param bool               $stratify draw the sample per human verdict, in the dataset's proportions
     * @param array<string, int> $strata   human verdict => examples drawn from it; set when stratified
     * @param ?int               $selected how many examples were selected; null until they are drawn
     */
    public function __construct(
        public ?int $limit = null,
        public ?int $sample = null,
        public ?int $seed = null,
        public bool $stratify = false,
        public array $strata = [],
        public ?int $selected = null,
    ) {
    }

    /**
     * The selection a run's config.json recorded. Older runs have no `stratify` and `strata`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): ?int => \is_int($data[$key] ?? null) ? $data[$key] : null;
        $strata = \is_array($data['strata'] ?? null) ? array_filter($data['strata'], \is_int(...)) : [];

        return new self(
            limit: $int('limit'),
            sample: $int('sample'),
            seed: $int('seed'),
            stratify: true === ($data['stratify'] ?? false),
            strata: array_combine(array_map(strval(...), array_keys($strata)), array_values($strata)),
            selected: $int('selected'),
        );
    }

    /**
     * The same selection with a seed picked when a sample has none, so the run can be repeated.
     */
    public function withSeedForSample(): self
    {
        if (null === $this->sample || null !== $this->seed) {
            return $this;
        }

        return new self($this->limit, $this->sample, random_int(1, 2 ** 31 - 1), $this->stratify, $this->strata, $this->selected);
    }

    /**
     * @param array<string, int> $strata
     */
    public function drawn(int $selected, array $strata): self
    {
        return new self($this->limit, $this->sample, $this->seed, $this->stratify, $this->stratify ? $strata : [], $selected);
    }

    /**
     * The config.json shape; `stratify` and `strata` only for a stratified sample.
     *
     * @return array{limit: ?int, sample: ?int, seed: ?int, selected: ?int, stratify?: true, strata?: array<string, int>}
     */
    public function toArray(): array
    {
        return ['limit' => $this->limit, 'sample' => $this->sample, 'seed' => $this->seed, 'selected' => $this->selected]
            + ($this->stratify ? ['stratify' => true, 'strata' => $this->strata] : []);
    }
}
