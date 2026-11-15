<?php

declare(strict_types=1);

namespace App\Command;

use App\Evaluation\Dataset\DatasetException;
use App\Evaluation\Evaluation;
use App\Evaluation\EvaluationException;
use App\Evaluation\EvaluationReport;
use App\Evaluation\EvaluationRequest;
use App\Evaluation\EvaluationRow;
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
        #[Option(description: 'Resume an interrupted run by its id; the other options come from the run')]
        ?string $resume = null,
    ): int {
        if (null !== $seed && null === $sample) {
            $io->error('--seed only makes sense with --sample.');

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
            $report = null !== $resume
                ? $this->evaluation->resume($resume, $onRow)
                : $this->evaluation->run(new EvaluationRequest(
                    $dataset ?? $this->defaultDataset,
                    $noCorrections ? null : ($corrections ?? $this->defaultCorrections),
                    $limit,
                    $sample,
                    $seed,
                ), $onRow);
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
        $corrected = array_filter((array) ($config['correctedAnswerIds'] ?? []), \is_string(...));
        $tokens = [0, 0];
        foreach ($report->rows as $row) {
            $tokens[0] += $row->promptTokens;
            $tokens[1] += $row->completionTokens;
        }

        $io->title('Evaluation (fills a Symfony AI gap: no evaluation runner in Symfony AI)');
        $io->horizontalTable(
            ['Run id', 'Report', 'Examples', 'Errors', 'Duplicates dropped', 'Corrections applied', 'Agreement', 'Rejection precision', 'Rejection recall', 'Rejection F1', 'False-rejection rate', 'Missed-violation rate', 'Escalation rate', 'Automatic accuracy', 'Guardrail false positives', 'Tokens in / out'],
            [[
                $report->runId,
                $report->directory,
                $m->examples,
                $m->errors,
                $config['duplicatesDropped'] ?? 0,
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
            ]],
        );

        $io->section('Confusion matrix (rows: human, columns: pipeline)');
        $io->table(['human \\ pipeline', 'approved', 'rejected', 'escalated'], array_map(
            static fn (string $human, array $counts): array => [$human, ...array_values($counts)],
            array_keys($m->confusionMatrix),
            $m->confusionMatrix,
        ));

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
    }

    private static function percent(?float $ratio): string
    {
        return null === $ratio ? 'n/a' : \sprintf('%.1f %%', 100 * $ratio);
    }
}
