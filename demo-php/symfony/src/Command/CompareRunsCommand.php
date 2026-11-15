<?php

declare(strict_types=1);

namespace App\Command;

use App\Evaluation\EvaluationException;
use App\Evaluation\ReportStore;
use App\Evaluation\RunComparison;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Compares two evaluation runs (for example before and after a prompt change). Fills a Symfony AI
 * gap: Symfony AI has no evaluation runs to compare (see App\Evaluation\RunComparison).
 */
#[AsCommand(name: 'app:evaluate:compare', description: 'List the examples whose outcome changed between two evaluation runs, and the metric deltas')]
final readonly class CompareRunsCommand
{
    private const array COUNTS = ['examples', 'errors', 'guardrailFalsePositives', 'cost.totalTokens'];

    public function __construct(
        private ReportStore $reports,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The baseline: a run id, run directory or report.json')]
        string $base,
        #[Argument(description: 'The run to compare with it: a run id, run directory or report.json')]
        string $candidate,
    ): int {
        try {
            $comparison = RunComparison::of($this->reports->report($base), $this->reports->report($candidate));
        } catch (EvaluationException|\JsonException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title(\sprintf('%s -> %s', $comparison->baseRunId, $comparison->candidateRunId));
        $io->section(\sprintf('%d of %d examples changed outcome', \count($comparison->changed), $comparison->compared));
        if ([] !== $comparison->changed) {
            $io->table(['answer', 'human', 'base', 'candidate', 'base agrees', 'candidate agrees', 'text'], array_map(
                static fn (array $c): array => [$c['answerId'], $c['humanVerdict'], $c['base'], $c['candidate'], $c['baseAgrees'] ? 'yes' : 'no', $c['candidateAgrees'] ? 'yes' : 'no', mb_strimwidth(str_replace("\n", ' ', $c['text']), 0, 80, '…')],
                $comparison->changed,
            ));
        }
        foreach (['Only in the base run' => $comparison->onlyInBase, 'Only in the candidate run' => $comparison->onlyInCandidate] as $title => $ids) {
            if ([] !== $ids) {
                $io->text(\sprintf('%s: %s', $title, implode(', ', $ids)));
            }
        }

        $io->section('Metric deltas (candidate - base)');
        $io->table(['metric', 'base', 'candidate', 'delta'], array_map(
            static fn (string $name, array $d): array => [$name, self::value($name, $d['base']), self::value($name, $d['candidate']), self::delta($name, $d['delta'])],
            array_keys($comparison->deltas),
            $comparison->deltas,
        ));

        return Command::SUCCESS;
    }

    private static function value(string $name, int|float|null $value): string
    {
        return match (true) {
            null === $value => 'n/a',
            \in_array($name, self::COUNTS, true) => (string) $value,
            str_starts_with($name, 'cost.') => \sprintf('$%.4f', $value),
            str_starts_with($name, 'latency.') => \sprintf('%d ms', $value),
            default => \sprintf('%.1f %%', 100 * $value),
        };
    }

    private static function delta(string $name, int|float|null $delta): string
    {
        return match (true) {
            null === $delta => 'n/a',
            \in_array($name, self::COUNTS, true) => \sprintf('%+d', $delta),
            str_starts_with($name, 'cost.') => \sprintf('%+.4f $', $delta),
            str_starts_with($name, 'latency.') => \sprintf('%+d ms', $delta),
            default => \sprintf('%+.1f pp', 100 * $delta),
        };
    }
}
