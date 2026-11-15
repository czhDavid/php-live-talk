<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Enum\EvaluationMode;
use App\Moderation\Enum\RuleEngine;

/**
 * What to evaluate: the dataset, the label corrections, which examples (Selection) and how the
 * run reaches the model. A stratified sample keeps the share of approved and rejected answers, so
 * a small sample still has human rejections to score.
 */
final readonly class EvaluationRequest
{
    /**
     * @param ?string        $correctionsPath label corrections applied on load; null for none
     * @param Selection      $selection       a seeded sample, then a limit; a sample without a seed gets a random one, recorded
     * @param EvaluationMode $mode            live or record; a replay starts from a recorded run (Evaluation::replay())
     * @param RuleEngine     $engine          what checks the rules: the Claude rule agents or Laya
     */
    public function __construct(
        public string $datasetPath,
        public ?string $correctionsPath = null,
        public Selection $selection = new Selection(),
        public EvaluationMode $mode = EvaluationMode::Live,
        public RuleEngine $engine = RuleEngine::Agents,
    ) {
    }
}
