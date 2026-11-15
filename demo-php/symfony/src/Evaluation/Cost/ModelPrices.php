<?php

declare(strict_types=1);

namespace App\Evaluation\Cost;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Per-model token prices from configuration (parameter `app.evaluation.model_prices`), in USD per
 * million tokens. A price key matches every reported model id that contains it, so
 * `claude-haiku-5-5` prices `eu.anthropic.claude-haiku-5-5` too; the longest matching key wins.
 *
 * Fills a Symfony AI gap: token usage comes from Symfony AI result metadata, but Symfony AI has
 * no price table or cost estimate.
 */
final readonly class ModelPrices
{
    /**
     * @param array<string, array{input: float, output: float}> $prices model id (or part of it) => USD per million input / output tokens
     */
    public function __construct(
        #[Autowire(param: 'app.evaluation.model_prices')]
        private array $prices,
    ) {
    }

    /**
     * @return ?array{input: float, output: float}
     */
    public function priceFor(?string $model): ?array
    {
        if (null === $model) {
            return null;
        }
        $match = null;
        foreach (array_keys($this->prices) as $key) {
            if (str_contains($model, $key) && (null === $match || \strlen($key) > \strlen($match))) {
                $match = $key;
            }
        }

        return null === $match ? null : ['input' => (float) $this->prices[$match]['input'], 'output' => (float) $this->prices[$match]['output']];
    }

    public function costOf(?string $model, int $promptTokens, int $completionTokens): ?float
    {
        $price = $this->priceFor($model);

        return null === $price ? null : ($promptTokens * $price['input'] + $completionTokens * $price['output']) / 1e6;
    }

    /**
     * The cost of one review: the sum over its trace stages that used tokens. Null when a stage
     * that used tokens has no price.
     *
     * @param list<array<string, mixed>> $trace
     */
    public function costOfTrace(array $trace): ?float
    {
        $total = 0.0;
        foreach ($trace as $stage) {
            [$model, $in, $out] = self::usageOf($stage);
            if (0 === $in + $out) {
                continue;
            }
            $cost = $this->costOf($model, $in, $out);
            if (null === $cost) {
                return null;
            }
            $total += $cost;
        }

        return $total;
    }

    /**
     * @return array<string, array{input: float, output: float}>
     */
    public function all(): array
    {
        return $this->prices;
    }

    /**
     * @param array<string, mixed> $stage
     *
     * @return array{?string, int, int}
     */
    public static function usageOf(array $stage): array
    {
        $model = $stage['model'] ?? null;

        return [
            \is_string($model) ? $model : null,
            \is_int($stage['promptTokens'] ?? null) ? $stage['promptTokens'] : 0,
            \is_int($stage['completionTokens'] ?? null) ? $stage['completionTokens'] : 0,
        ];
    }
}
