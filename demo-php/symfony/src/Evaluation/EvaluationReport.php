<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Cost\RunCost;
use App\Evaluation\Cost\RunLatency;

final readonly class EvaluationReport
{
    /**
     * @param string                                                                                                                                                                                                    $directory            where config.json, rows.jsonl and report.json are
     * @param RunConfig                                                                                                                                                                                                 $config               the configuration snapshot taken when the run started
     * @param list<EvaluationRow>                                                                                                                                                                                       $rows                 in dataset order
     * @param array<string, list<string>>                                                                                                                                                                               $models               model ids the provider reported, by stage (Symfony AI agents don't expose their configured model behind the debug decorator)
     * @param list<array{answerId: string, questionId: string, length: int, humanVerdict: string, pipelineDecision: string, outcome: string, violatedRules: list<string>, borderlineRules: list<string>, text: string}> $correctionCandidates short answers the pipeline disagrees on, for the user to review (see CorrectionCandidates)
     */
    public function __construct(
        public string $runId,
        public string $directory,
        public RunConfig $config,
        public EvaluationMetrics $metrics,
        public array $rows,
        public array $models = [],
        public array $correctionCandidates = [],
        public ?RunCost $cost = null,
        public ?RunLatency $latency = null,
    ) {
    }
}
