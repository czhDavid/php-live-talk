<?php

declare(strict_types=1);

namespace App\Evaluation;

final readonly class EvaluationReport
{
    /**
     * @param string                      $directory where config.json, rows.jsonl and report.json are
     * @param array<string, mixed>        $config    the configuration snapshot taken when the run started
     * @param list<EvaluationRow>         $rows      in dataset order
     * @param array<string, list<string>> $models    model ids the provider reported, by stage (Symfony AI agents don't expose their configured model behind the debug decorator)
     */
    public function __construct(
        public string $runId,
        public string $directory,
        public array $config,
        public EvaluationMetrics $metrics,
        public array $rows,
        public array $models = [],
    ) {
    }
}
