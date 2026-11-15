<?php

declare(strict_types=1);

namespace App\Moderation\RuleCheck;

use App\Moderation\Enum\RuleOutcome;
use App\Moderation\ModerationException;
use App\Moderation\RuleFinding;
use App\Moderation\TraceEntry;
use Symfony\AI\Platform\Bridge\Decision\Answer\Answers;
use Symfony\AI\Platform\Bridge\Decision\Evaluation;
use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks each rule with Laya, a local decision model (ModernBERT scorer, no text generation)
 * served by Ollama. Each rule is one yes/no ("noul") question about the review, sent through
 * Symfony AI's Ollama bridge as a Decision Evaluation; Laya answers with a calibrated
 * probability that the rule is violated, which thresholds turn into a rule finding.
 *
 * One request per rule, so each rule keeps its own trace entry, duration and token usage.
 * Laya can't quote text, so its findings carry no evidence; the reason states the probability.
 */
#[AsTaggedItem('laya')]
final readonly class LayaRuleChecker implements RuleChecker
{
    private const string QUESTION_ID = 'violated';

    /**
     * @param array<string, array{instructions: string, true?: string, false?: string}> $questions by rule id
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
            $result = $this->platform->invoke($this->model, new Evaluation($review, [
                self::QUESTION_ID => new NoulQuestion($question['instructions'], $question['true'] ?? null, $question['false'] ?? null),
            ]))->getResult();
            $answers = $result->getContent();
            if (!$answers instanceof Answers) {
                throw new \UnexpectedValueException(\sprintf('Expected decision answers, got "%s".', get_debug_type($answers)));
            }
            $probability = $answers->getNoul(self::QUESTION_ID)->getProbability();
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure(\sprintf('Laya rule check "%s"', $ruleId), $e);
        }

        $outcome = match (true) {
            $probability >= $this->violatedThreshold => RuleOutcome::Violated,
            $probability >= $this->borderlineThreshold => RuleOutcome::Borderline,
            default => RuleOutcome::Clear,
        };
        $reason = \sprintf('Laya scored a %d %% probability that this rule is violated.', (int) round($probability * 100));

        return new CheckedRule(
            new RuleFinding($ruleId, $outcome, '', $reason),
            TraceEntry::record(
                $ruleId,
                TraceEntry::summarize($review),
                new LayaRuleScore($ruleId, $outcome, round($probability, 3), $reason, $question['instructions'], $this->model),
                $outcome->value,
                $start,
                $result,
            ),
        );
    }
}
