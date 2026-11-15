<?php

declare(strict_types=1);

namespace App\Evaluation\Dataset;

final readonly class Dataset
{
    /**
     * @param list<Example> $examples           in file order, deduplicated by answer id
     * @param string        $hash               sha256 of the dataset file
     * @param int           $duplicatesDropped  rows dropped because their answer id was already read
     * @param list<string>  $correctedAnswerIds answer ids a label correction was applied to
     * @param ?string       $correctionsHash    sha256 of the corrections file, null without one
     */
    public function __construct(
        public array $examples,
        public string $hash,
        public int $duplicatesDropped,
        public array $correctedAnswerIds,
        public ?string $correctionsHash,
    ) {
    }
}
