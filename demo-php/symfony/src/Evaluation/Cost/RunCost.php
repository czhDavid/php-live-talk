<?php

declare(strict_types=1);

namespace App\Evaluation\Cost;

use App\Evaluation\EvaluationRow;

/**
 * Token usage and estimated cost of a run, summed over every attempted example (error rows
 * included: a failed call can still cost money). Tokens come from Symfony AI's `token_usage`
 * result metadata, recorded per stage in each row's trace; prices from {@see ModelPrices}.
 *
 * Fills a Symfony AI gap: Symfony AI has no cost estimate.
 */
final readonly class RunCost
{
    /**
     * @param ?float                                                                                      $estimatedCostUsd  sum over the priced models; models without a price are listed in $unpricedModels
     * @param array<string, array{calls: int, promptTokens: int, completionTokens: int, costUsd: ?float}> $perModel          by the model id the provider reported ("unknown" when it reported none)
     * @param list<string>                                                                                $unpricedModels    models that used tokens but have no configured price
     * @param ?float                                                                                      $costPerExampleUsd estimated cost divided by the attempted examples
     */
    public function __construct(
        public string $currency,
        public int $promptTokens,
        public int $completionTokens,
        public int $totalTokens,
        public ?float $estimatedCostUsd,
        public ?float $costPerExampleUsd,
        public array $perModel,
        public array $unpricedModels,
    ) {
    }

    /**
     * @param list<EvaluationRow> $rows
     */
    public static function fromRows(array $rows, ModelPrices $prices): self
    {
        $perModel = [];
        foreach ($rows as $row) {
            foreach ($row->trace as $stage) {
                [$model, $in, $out] = ModelPrices::usageOf($stage);
                if (0 === $in + $out) {
                    continue;
                }
                $key = $model ?? 'unknown';
                $perModel[$key] ??= ['calls' => 0, 'promptTokens' => 0, 'completionTokens' => 0, 'costUsd' => null];
                ++$perModel[$key]['calls'];
                $perModel[$key]['promptTokens'] += $in;
                $perModel[$key]['completionTokens'] += $out;
            }
        }
        ksort($perModel);

        $total = 0.0;
        $unpriced = [];
        foreach ($perModel as $model => $usage) {
            $cost = $prices->costOf('unknown' === $model ? null : $model, $usage['promptTokens'], $usage['completionTokens']);
            $perModel[$model]['costUsd'] = $cost;
            if (null === $cost) {
                $unpriced[] = $model;
            } else {
                $total += $cost;
            }
        }

        $promptTokens = array_sum(array_column($perModel, 'promptTokens'));
        $completionTokens = array_sum(array_column($perModel, 'completionTokens'));

        return new self(
            currency: 'USD',
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $promptTokens + $completionTokens,
            estimatedCostUsd: $total,
            costPerExampleUsd: [] === $rows ? null : $total / \count($rows),
            perModel: $perModel,
            unpricedModels: $unpriced,
        );
    }
}
