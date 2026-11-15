<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\AI\Platform\Bridge\Decision\Answer\Answers;
use Symfony\AI\Platform\Bridge\Decision\Answer\NoulAnswer;
use Symfony\AI\Platform\Bridge\Decision\Evaluation;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Scripted Laya answers for Symfony AI's MockPlatformFactory (wired as the Ollama platform in the
 * test env). Each request is one rule's yes/no question; the rule is recognised by its question
 * text from config/laya.yaml. Unscripted rules answer a clear 5 % violation probability.
 */
final class ScriptedLaya
{
    /** @var array<string, float> */
    private array $probabilities = [];

    /** @var list<string> */
    private array $calledRules = [];

    private ?\Throwable $failure = null;

    /**
     * @param array<string, array{instructions: string}> $questions
     */
    public function __construct(
        #[Autowire('%app.laya.rule_questions%')]
        private readonly array $questions,
    ) {
    }

    public function violationProbability(string $ruleId, float $probability): void
    {
        $this->probabilities[$ruleId] = $probability;
    }

    public function failWith(\Throwable $failure): void
    {
        $this->failure = $failure;
    }

    /**
     * @return list<string> the rules Laya was asked about, in call order
     */
    public function calledRules(): array
    {
        return $this->calledRules;
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public function __invoke(Model $model, array|string|object $input, array $options): ResultInterface
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        $payload = $input instanceof Evaluation ? $input->jsonSerialize() : (array) $input;
        $instructions = array_values($payload['questions'] ?? [])[0]['instructions'] ?? null;
        $ruleId = array_find_key($this->questions, static fn (array $question): bool => $question['instructions'] === $instructions)
            ?? throw new \LogicException('The Laya request asks no known rule question.');
        $this->calledRules[] = $ruleId;

        $questionId = array_key_first($payload['questions']);
        $result = new ObjectResult(new Answers([$questionId => new NoulAnswer($this->probabilities[$ruleId] ?? 0.05)]));
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 90, completionTokens: 0));

        return $result;
    }
}
