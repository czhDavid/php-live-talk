<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * What to evaluate. A sample is drawn first (seeded, so it is reproducible), then the limit
 * keeps the first N of what remains, in dataset order. A stratified sample keeps the share of
 * approved and rejected answers, so a small sample still has human rejections to score.
 */
final readonly class EvaluationRequest
{
    /**
     * @param ?string        $correctionsPath label corrections applied on load; null for none
     * @param ?int           $limit           only the first N examples
     * @param ?int           $sample          a random sample of N examples
     * @param ?int           $seed            the sample's seed; a random one is picked and recorded when null
     * @param bool           $stratify        draw the sample per human verdict, in the dataset's proportions
     * @param EvaluationMode $mode            live or record; a replay starts from a recorded run (Evaluation::replay())
     */
    public function __construct(
        public string $datasetPath,
        public ?string $correctionsPath = null,
        public ?int $limit = null,
        public ?int $sample = null,
        public ?int $seed = null,
        public bool $stratify = false,
        public EvaluationMode $mode = EvaluationMode::Live,
    ) {
    }
}
