<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Answer text length buckets for the per-length metrics. Short answers are a known hard case
 * (humans discard some that the policy allows); in the export, rejections pile up over 150
 * characters. Length is counted in characters of the trimmed text.
 */
final class LengthBucket
{
    public const int SHORT_MAX = 30;
    public const int MEDIUM_MAX = 150;

    public static function of(string $text): string
    {
        $length = self::length($text);

        return match (true) {
            $length <= self::SHORT_MAX => '0-'.self::SHORT_MAX,
            $length <= self::MEDIUM_MAX => (self::SHORT_MAX + 1).'-'.self::MEDIUM_MAX,
            default => (self::MEDIUM_MAX + 1).'+',
        };
    }

    public static function isShort(string $text): bool
    {
        return self::length($text) <= self::SHORT_MAX;
    }

    public static function length(string $text): int
    {
        return mb_strlen(trim($text));
    }
}
