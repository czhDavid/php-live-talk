<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\Dto\CheckedRule;
use App\Moderation\Dto\LayaRuleScore;
use App\Moderation\Dto\RuleFinding;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\RuleOutcome;
use App\Moderation\ModerationException;
use Symfony\AI\Platform\Bridge\Decision\Answer\Answers;
use Symfony\AI\Platform\Bridge\Decision\Evaluation;
use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks each rule with Laya, a local decision model served by Ollama.
 *
 * Per rule: ask Laya one yes/no question about the review (config/laya.yaml), read the
 * probability of "yes, the rule is violated", and turn it into an outcome with two thresholds.
 * One request per rule, so each rule gets its own trace entry, duration and token usage.
 *
 * Laya scores text but can't quote it, so findings carry no evidence; the reason states the
 * probability instead.
 */
#[AsTaggedItem('laya')]
final readonly class LayaRuleChecker implements RuleChecker
{
    /**
     * @param non-empty-string      $model     the Ollama model tag (LAYA_MODEL)
     * @param array<string, string> $questions one yes/no question per rule id
     */
    public function __construct(
        #[Autowire(service: 'ai.platform.ollama')]
        private PlatformInterface $platform,
        #[Autowire('%env(LAYA_MODEL)%')]
        private string $model,
        #[Autowire('%app.laya.rule_questions%')]
        private array $questions,
        #[Autowire('%app.laya.violated_threshold%')]
        private float $violatedThreshold,
        #[Autowire('%app.laya.borderline_threshold%')]
        private float $borderlineThreshold,
    ) {
    }

    public function check(string $review): iterable
    {
        foreach ($this->ruleIds() as $ruleId) {
            yield $this->checkRule($ruleId, $review);
        }
    }

    /**
     * The rules Laya has a question for, in natural order.
     *
     * @return list<string>
     */
    public function ruleIds(): array
    {
        $ids = array_keys($this->questions);
        natsort($ids);

        return array_values($ids);
    }

    private function checkRule(string $ruleId, string $review): CheckedRule
    {
        $start = hrtime(true);
        $question = $this->questions[$ruleId];

        try {
            $result = $this->ask($question, $review);
            $probability = self::violationProbability($result);
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure(\sprintf('Laya rule check "%s"', $ruleId), $e);
        }

        $outcome = $this->outcomeFor($probability);
        $reason = \sprintf('Laya scored a %d %% probability that this rule is violated.', (int) round($probability * 100));
        $score = new LayaRuleScore($ruleId, $outcome, round($probability, 3), $reason, $question, $this->model);

        return new CheckedRule(
            new RuleFinding($ruleId, $outcome, evidence: '', reason: $reason),
            TraceEntry::record($ruleId, TraceEntry::summarize($review), $score, $outcome->value, $start, $result),
        );
    }

    /**
     * One Symfony AI Decision evaluation: the review plus a single yes/no ("noul") question.
     */
    private function ask(string $question, string $review): ResultInterface
    {
        $evaluation = new Evaluation($review, ['violated' => new NoulQuestion($question)]);

        return $this->platform->invoke($this->model, $evaluation)->getResult();
    }

    private static function violationProbability(ResultInterface $result): float
    {
        $answers = $result->getContent();
        if (!$answers instanceof Answers) {
            throw new \UnexpectedValueException(\sprintf('Expected decision answers, got "%s".', get_debug_type($answers)));
        }

        return $answers->getNoul('violated')->getProbability();
    }

    private function outcomeFor(float $probability): RuleOutcome
    {
        return match (true) {
            $probability >= $this->violatedThreshold => RuleOutcome::Violated,
            $probability >= $this->borderlineThreshold => RuleOutcome::Borderline,
            default => RuleOutcome::Clear,
        };
    }
}
