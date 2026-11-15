<?php

declare(strict_types=1);

namespace App\Command;

use App\Evaluation\Dataset\DatasetException;
use App\Evaluation\Enum\EvaluationMode;
use App\Evaluation\Evaluation;
use App\Evaluation\EvaluationException;
use App\Evaluation\EvaluationReport;
use App\Evaluation\EvaluationRequest;
use App\Evaluation\EvaluationRow;
use App\Evaluation\LengthBucket;
use App\Evaluation\RunConfig;
use App\Evaluation\Selection;
use App\Moderation\Enum\RuleEngine;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Evaluates the moderation pipeline against human-moderated answers. Fills a Symfony AI gap:
 * Symfony AI has no evaluation runner (see App\Evaluation\Evaluation).
 *
 * Every example makes real model calls (about 13 per answer), so iterate with --limit or --sample.
 */
#[AsCommand(name: 'app:evaluate', description: 'Run the moderation pipeline over a human-moderated dataset and report agreement with the humans')]
final readonly class EvaluateCommand
{
    public function __construct(
        private Evaluation $evaluation,
        #[Autowire('%kernel.project_dir%/var/eval-data/atmoskop_public_text_answer.csv')]
        private string $defaultDataset,
        #[Autowire('%kernel.project_dir%/eval/label-corrections.csv')]
        private string $defaultCorrections,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The export: headerless CSV with answer id, review id, question id, text, status, timestamp (default: var/eval-data/atmoskop_public_text_answer.csv)')]
        ?string $dataset = null,
        #[Option(description: 'Label corrections to apply (default: eval/label-corrections.csv)')]
        ?string $corrections = null,
        #[Option(description: 'Apply no label corrections')]
        bool $noCorrections = false,
        #[Option(description: 'Evaluate only the first N examples (after sampling)')]
        ?int $limit = null,
        #[Option(description: 'Evaluate a random sample of N examples')]
        ?int $sample = null,
        #[Option(description: 'Seed for --sample (a random one is picked and recorded when omitted)')]
        ?int $seed = null,
        #[Option(description: 'Draw --sample per human verdict, keeping the share of approved and rejected answers')]
        bool $stratify = false,
        #[Option(description: 'Resume an interrupted run by its id; the other options come from the run')]
        ?string $resume = null,
        #[Option(description: 'Record the model responses (one cassette per answer under the run directory in var/) so the run can be replayed')]
        bool $record = false,
        #[Option(description: 'Re-score a recorded run by its id with no model calls; the examples come from that run')]
        ?string $replay = null,
        #[Option(description: 'What checks the rules: "agents" (Claude rule agents) or "laya" (local Laya decision model)')]
        RuleEngine $engine = RuleEngine::Agents,
    ): int {
        if (RuleEngine::Agents !== $engine && (null !== $replay || null !== $resume)) {
            $io->error('--resume and --replay take the engine from the run; drop --engine.');

            return Command::INVALID;
        }
        if (null !== $replay && (null !== $dataset || null !== $corrections || $noCorrections || null !== $limit || null !== $sample || null !== $seed || $stratify || null !== $resume || $record)) {
            $io->error('--replay takes no other options: the dataset, corrections and examples come from the recorded run.');

            return Command::INVALID;
        }
        if ($record && null !== $resume) {
            $io->error('--resume continues a run in the mode it started with; drop --record.');

            return Command::INVALID;
        }
        if (null !== $seed && null === $sample) {
            $io->error('--seed only makes sense with --sample.');

            return Command::INVALID;
        }
        if ($stratify && null === $sample) {
            $io->error('--stratify only makes sense with --sample.');

            return Command::INVALID;
        }
        if ((null !== $limit && $limit < 1) || (null !== $sample && $sample < 1)) {
            $io->error('--limit and --sample must be at least 1.');

            return Command::INVALID;
        }

        $progress = $io->createProgressBar();
        $onRow = static function (EvaluationRow $row) use ($progress): void {
            $progress->setMessage($row->answerId);
            $progress->advance();
        };

        try {
            $report = match (true) {
                null !== $replay => $this->evaluation->replay($replay, $onRow),
                null !== $resume => $this->evaluation->resume($resume, $onRow),
                default => $this->evaluation->run(new EvaluationRequest(
                    $dataset ?? $this->defaultDataset,
                    $noCorrections ? null : ($corrections ?? $this->defaultCorrections),
                    new Selection($limit, $sample, $seed, $stratify),
                    $record ? EvaluationMode::Record : EvaluationMode::Live,
                    $engine,
                ), $onRow),
            };
        } catch (DatasetException|EvaluationException $e) {
            $io->newLine();
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $progress->finish();
        $io->newLine(2);

        self::printReport($io, $report);

        return Command::SUCCESS;
    }

    private static function printReport(SymfonyStyle $io, EvaluationReport $report): void
    {
        $m = $report->metrics;
        $config = $report->config;
        $corrected = $config->correctedAnswerIds;
        $tokens = [0, 0];
        foreach ($report->rows as $row) {
            $tokens[0] += $row->promptTokens;
            $tokens[1] += $row->completionTokens;
        }

        $io->title('Evaluation (fills a Symfony AI gap: no evaluation runner in Symfony AI)');
        $io->horizontalTable(
            ['Run id', 'Mode', 'Rule engine', 'Report', 'Sample', 'Examples', 'Errors', 'Duplicates dropped', 'Corrections applied', 'Agreement', 'Rejection precision', 'Rejection recall', 'Rejection F1', 'False-rejection rate', 'Missed-violation rate', 'Escalation rate', 'Automatic accuracy', 'Guardrail false positives (blocked or suspicious)', 'Tokens in / out', 'Estimated cost', 'Latency p50 / p95'],
            [[
                $report->runId,
                self::mode($config),
                $config->engine->label(),
                $report->directory,
                self::sample($config),
                $m->examples,
                $m->errors,
                $config->duplicatesDropped,
                \sprintf('%d%s', \count($corrected), [] === $corrected ? '' : ' ('.implode(', ', $corrected).')'),
                self::percent($m->agreement),
                self::percent($m->rejectionPrecision),
                self::percent($m->rejectionRecall),
                self::percent($m->rejectionF1),
                self::percent($m->falseRejectionRate),
                self::percent($m->missedViolationRate),
                self::percent($m->escalationRate),
                \sprintf('%s of %d', self::percent($m->automaticAccuracy), $m->automaticDecisions),
                $m->guardrailFalsePositives,
                \sprintf('%d / %d', ...$tokens),
                self::cost($report),
                null === $report->latency?->p50Ms ? 'n/a' : \sprintf('%d ms / %d ms%s', $report->latency->p50Ms, $report->latency->p95Ms, EvaluationMode::Replay === $config->mode ? ' (replay, not the model)' : ''),
            ]],
        );

        $io->section('Confusion matrix (rows: human, columns: pipeline)');
        $io->table(['human \\ pipeline', 'approved', 'rejected', 'escalated'], array_map(
            static fn (string $human, array $counts): array => [$human, ...array_values($counts)],
            array_keys($m->confusionMatrix),
            $m->confusionMatrix,
        ));

        foreach (['Per question' => $m->perQuestion, \sprintf('Per text length (characters, trimmed; short answers are up to %d)', LengthBucket::SHORT_MAX) => $m->perLengthBucket] as $title => $breakdown) {
            if ([] === $breakdown) {
                continue;
            }
            $io->section($title);
            $io->table(['', 'examples', 'human approved / rejected', 'false rejections', 'false-rejection rate', 'missed violations', 'missed-violation rate', 'agreement'], array_map(
                static fn (int|string $group, array $b): array => [(string) $group, $b['examples'], \sprintf('%d / %d', $b['humanApproved'], $b['humanRejected']), $b['falseRejections'], self::percent($b['falseRejectionRate']), $b['missedViolations'], self::percent($b['missedViolationRate']), self::percent($b['agreement'])],
                array_keys($breakdown),
                $breakdown,
            ));
        }

        if ([] !== $m->perRule) {
            $io->section(\sprintf('Per rule (%d examples with rule labels)', $m->ruleLabelledExamples));
            $io->table(['rule', 'labelled', 'flagged', 'precision', 'recall'], array_map(
                static fn (string $rule, array $r): array => [$rule, $r['labelled'], $r['flagged'], self::percent($r['precision']), self::percent($r['recall'])],
                array_keys($m->perRule),
                $m->perRule,
            ));
        }
        if ([] !== $m->rulesFiredOnHumanRejected) {
            $io->section('Rule agents that found a violation on human-rejected answers (diagnostic, not a score)');
            $io->table(['rule', 'answers'], array_map(null, array_keys($m->rulesFiredOnHumanRejected), array_values($m->rulesFiredOnHumanRejected)));
        }

        if ([] !== $report->correctionCandidates) {
            $io->section(\sprintf('Label correction candidates: short answers the pipeline disagrees on (%d)', \count($report->correctionCandidates)));
            $io->text('Nothing was corrected. Review each one; add only confirmed corrections to eval/label-corrections.csv.');
            $io->table(['answer', 'question', 'length', 'human', 'pipeline', 'outcome', 'rules (violated / borderline)', 'text'], array_map(
                static fn (array $c): array => [
                    $c['answerId'], $c['questionId'], $c['length'], $c['humanVerdict'], $c['pipelineDecision'], $c['outcome'],
                    implode(', ', $c['violatedRules']).([] === $c['borderlineRules'] ? '' : ' / '.implode(', ', $c['borderlineRules'])),
                    str_replace(["\r\n", "\n"], ' ', $c['text']),
                ],
                $report->correctionCandidates,
            ));
        }
    }

    private static function sample(RunConfig $config): string
    {
        $selection = $config->selection;
        if (null === $selection->sample) {
            return 'all';
        }
        $stratified = $selection->stratify
            ? ', stratified: '.implode(', ', array_map(static fn (string $verdict, int $n): string => \sprintf('%s %d', $verdict, $n), array_keys($selection->strata), $selection->strata))
            : '';

        return \sprintf('%d (seed %s%s)', $selection->sample, $selection->seed ?? '?', $stratified);
    }

    private static function mode(RunConfig $config): string
    {
        return EvaluationMode::Replay === $config->mode && null !== $config->replayOf ? 'replay of '.$config->replayOf : $config->mode->value;
    }

    private static function cost(EvaluationReport $report): string
    {
        $cost = $report->cost;
        if (null === $cost) {
            return 'n/a';
        }
        $text = \sprintf('$%.4f (%s per answer)', $cost->estimatedCostUsd, null === $cost->costPerExampleUsd ? 'n/a' : \sprintf('$%.4f', $cost->costPerExampleUsd));
        if ([] !== $cost->unpricedModels) {
            $text .= ', no price for '.implode(', ', $cost->unpricedModels);
        }

        return $text;
    }

    private static function percent(?float $ratio): string
    {
        return null === $ratio ? 'n/a' : \sprintf('%.1f %%', 100 * $ratio);
    }
}
