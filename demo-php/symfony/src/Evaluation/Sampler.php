<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Evaluation\Dataset\Example;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Draws the examples a Selection names: a seeded sample (per human verdict when stratified, with
 * proportional allocation), then the limit. Both keep dataset order, and the same selection over
 * the same dataset always draws the same examples (resume and replay rely on it).
 */
final class Sampler
{
    /**
     * @param list<Example> $examples
     *
     * @return array{list<Example>, Selection} the drawn examples, and the selection with how many were drawn (and per stratum)
     */
    public static function draw(array $examples, Selection $selection): array
    {
        $strata = [];
        $sample = $selection->sample;
        if ([] !== $examples && null !== $sample && $sample > 0 && $sample < \count($examples)) {
            $randomizer = new Randomizer(new Mt19937($selection->seed));
            if ($selection->stratify) {
                $byVerdict = [];
                foreach ($examples as $key => $example) {
                    $byVerdict[$example->humanVerdict->value][$key] = $example;
                }
                ksort($byVerdict);
                $strata = self::allocate(array_map(\count(...), $byVerdict), $sample);
                $keys = [];
                foreach ($byVerdict as $verdict => $stratum) {
                    if ($strata[$verdict] > 0) {
                        $keys = [...$keys, ...$randomizer->pickArrayKeys($stratum, $strata[$verdict])];
                    }
                }
            } else {
                // Keys come back in dataset order, so the sample keeps the file's order.
                $keys = $randomizer->pickArrayKeys($examples, $sample);
            }
            $examples = array_values(array_intersect_key($examples, array_flip($keys)));
        }
        $examples = null === $selection->limit ? $examples : \array_slice($examples, 0, $selection->limit);

        return [$examples, $selection->drawn(\count($examples), $strata)];
    }

    /**
     * Proportional allocation with largest remainders, so the sizes add up to the sample.
     *
     * @param array<string, int> $sizes stratum => examples in it
     *
     * @return array<string, int> stratum => examples to draw from it
     */
    private static function allocate(array $sizes, int $sample): array
    {
        $total = array_sum($sizes);
        $quotas = array_map(static fn (int $size): float => $sample * $size / $total, $sizes);
        $allocation = array_map(static fn (float $quota): int => (int) floor($quota), $quotas);
        $remainders = array_map(static fn (float $quota, int $whole): float => $quota - $whole, $quotas, $allocation);
        $remainders = array_combine(array_keys($quotas), $remainders);
        arsort($remainders);
        foreach (\array_slice(array_keys($remainders), 0, $sample - array_sum($allocation)) as $stratum) {
            ++$allocation[$stratum];
        }

        return $allocation;
    }
}
