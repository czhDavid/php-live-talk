<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Scripted replies for Symfony AI's MockPlatformFactory (wired as the Bedrock platform in the
 * test env). All rule agents share one model, so replies are dispatched on the RULE_ID marker
 * line in each agent's system prompt.
 */
final class ScriptedModel
{
    /** @var array<string, string|\Closure(): (string|ResultInterface)> */
    private array $replies = [];

    /** @var list<string> */
    private array $calledRules = [];

    private bool $clearByDefault = false;

    /**
     * @param string|\Closure(): (string|ResultInterface) $reply a JSON string becomes a TextResult with token usage
     */
    public function replyForRule(string $ruleId, string|\Closure $reply): void
    {
        $this->replies[$ruleId] = $reply;
    }

    /**
     * Rules without a scripted reply return a "clear" finding instead of failing, so a test
     * only scripts the rules it is about.
     */
    public function replyClearForUnscriptedRules(): void
    {
        $this->clearByDefault = true;
    }

    /**
     * @return list<string>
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
        $ruleId = $this->ruleIdOf($input);
        $this->calledRules[] = $ruleId;

        $reply = $this->replies[$ruleId]
            ?? ($this->clearByDefault ? \sprintf('{"ruleId": "%s", "outcome": "clear", "evidence": "", "reason": "Nothing found."}', $ruleId) : null)
            ?? throw new \LogicException(\sprintf('No scripted reply for "%s".', $ruleId));

        if ($reply instanceof \Closure) {
            $reply = $reply();
            if ($reply instanceof ResultInterface) {
                return $reply;
            }
        }

        // A new result per call: the agent runner mutates result metadata.
        $result = new TextResult($reply);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 120, completionTokens: 30));

        return $result;
    }

    /**
     * @param array<mixed>|string|object $input
     */
    private function ruleIdOf(array|string|object $input): string
    {
        $json = json_encode($input, \JSON_THROW_ON_ERROR);
        if (1 !== preg_match('/RULE_ID: (\w+)/', $json, $match)) {
            throw new \LogicException('The model input carries no RULE_ID marker.');
        }

        return $match[1];
    }
}
