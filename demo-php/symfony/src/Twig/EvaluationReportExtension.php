<?php

declare(strict_types=1);

namespace App\Twig;

use App\Evaluation\Report\Disagreement;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigTest;

/**
 * Formatting for the evaluation pages, which read report.json as decoded JSON.
 */
final class EvaluationReportExtension
{
    /**
     * A rate (0..1) as a percentage; a missing rate (zero denominator) as a dash.
     */
    #[AsTwigFilter('percent')]
    public function percent(mixed $rate): string
    {
        return \is_int($rate) || \is_float($rate) ? number_format($rate * 100, 1).' %' : '–';
    }

    /**
     * How a report row disagrees with the human verdict, or null when it agrees (or errored).
     *
     * @param array<string, mixed> $row
     */
    #[AsTwigFilter('disagreement')]
    public function disagreement(array $row): ?Disagreement
    {
        return Disagreement::of($row);
    }

    /**
     * Any scalar report value for display: numbers trimmed to 4 decimals, booleans as yes/no.
     */
    #[AsTwigFilter('report_scalar')]
    public function scalar(mixed $value): string
    {
        return match (true) {
            null === $value => '–',
            \is_bool($value) => $value ? 'yes' : 'no',
            \is_float($value) => rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'),
            \is_scalar($value) => (string) $value,
            default => json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '',
        };
    }

    /**
     * A report key that holds a rate (0..1) by the evaluation's naming: agreement, precision,
     * recall, accuracy, F1 or anything ending in "Rate".
     */
    #[AsTwigTest('report_rate')]
    public function isRate(mixed $key): bool
    {
        return \is_string($key) && 1 === preg_match('/(Rate|^agreement|Precision|Recall|Accuracy|F1)$|^(precision|recall|accuracy)$/', $key);
    }

    /**
     * A list of objects that share their keys, so it can be drawn as a table.
     */
    #[AsTwigTest('report_table')]
    public function isTable(mixed $value): bool
    {
        if (!\is_array($value) || [] === $value) {
            return false;
        }
        foreach ($value as $item) {
            if (!\is_array($item) || [] === $item || array_is_list($item)) {
                return false;
            }
            foreach ($item as $cell) {
                if (\is_array($cell)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Column names of a report table: the union of its rows' keys, in first-seen order.
     *
     * @param array<array-key, array<string, mixed>> $table
     *
     * @return list<string>
     */
    #[AsTwigFilter('report_columns')]
    public function columns(array $table): array
    {
        $columns = [];
        foreach ($table as $row) {
            foreach (array_keys($row) as $column) {
                $columns[(string) $column] = true;
            }
        }

        return array_map(strval(...), array_keys($columns));
    }
}
