<?php

declare(strict_types=1);

namespace App\Evaluation\Dataset;

/**
 * A dataset or corrections file that can't be loaded as a whole: a broken export must not
 * silently skew the metrics.
 */
final class DatasetException extends \RuntimeException
{
    public static function atRow(string $path, int $row, ?int $line, string $problem): self
    {
        return new self(\sprintf('%s, row %d%s: %s', basename($path), $row, null === $line ? '' : \sprintf(' (line %d)', $line), $problem));
    }

    public static function unreadable(string $path): self
    {
        return new self(\sprintf('Cannot read "%s".', $path));
    }
}
