<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Scripted replies for Symfony AI's MockPlatformFactory (wired as the Bedrock platform in the
 * test env). All agents share one model, so replies are dispatched on the RULE_ID / AGENT_ID
 * marker line in each agent's system prompt. The guardrail replies "clean" and the final pass
 * agrees unless scripted.
 */
final class ScriptedModel
{
    /** @var array<string, string|\Closure(string): (string|ResultInterface)> */
    private array $replies = [
        'guardrail' => '{"outcome": "clean", "evidence": "", "reason": "No injection attempt."}',
        'final_pass' => '{"agreement": "agree", "reason": "The findings hold up together."}',
    ];

    /** @var list<string> */
    private array $calledRules = [];

    private bool $clearByDefault = false;

    private string $askHumanQuestion = 'Is the borderline text a violation?';

    private bool $ignoreAskHuman = false;

    /**
     * The final pass answers with its scripted reply instead of calling ask_human.
     */
    public function ignoreAskHuman(): void
    {
        $this->ignoreAskHuman = true;
    }

    /**
     * What the final pass asks the human moderator when it calls ask_human.
     */
    public function askHumanWith(string $question): void
    {
        $this->askHumanQuestion = $question;
    }

    /**
     * @param string|\Closure(string): (string|ResultInterface) $reply a JSON string becomes a TextResult with token usage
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
     * @param string|\Closure(string): (string|ResultInterface) $reply
     */
    public function replyForAgent(string $agentId, string|\Closure $reply): void
    {
        $this->replies[$agentId] = $reply;
    }

    /**
     * Scripts a tool-calling agent: each model call of the agent takes the next reply, e.g. a
     * ToolCallResult per tool round and a final string answer. Running out of replies fails the call.
     */
    public function replyInSequenceForAgent(string $agentId, string|ResultInterface ...$replies): void
    {
        $this->replyForAgent($agentId, static function () use (&$replies, $agentId): string|ResultInterface {
            return array_shift($replies) ?? throw new \LogicException(\sprintf('No scripted reply left for "%s".', $agentId));
        });
    }

    /**
     * @return list<string> every called agent id, in call order (rules and the guardrail)
     */
    public function calledAgents(): array
    {
        return $this->calledRules;
    }

    /**
     * @return list<string> the called rule agents only
     */
    public function calledRules(): array
    {
        return array_values(array_filter($this->calledRules, static fn (string $id): bool => str_starts_with($id, 'rule_')));
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public function __invoke(Model $model, array|string|object $input, array $options): ResultInterface
    {
        $ruleId = $this->ruleIdOf($input);
        $this->calledRules[] = $ruleId;

        // Offered ask_human (the pause), the final pass calls it, unless a test makes it ignore the tool.
        // On resume the tool is offered again with tool_choice "none", and the final pass answers.
        $offered = array_map(static fn ($tool) => $tool instanceof Tool ? $tool->getName() : ($tool['function']['name'] ?? $tool['name'] ?? null), $options['tools'] ?? []);
        if (\in_array('ask_human', $offered, true) && 'none' !== ($options['tool_choice']['type'] ?? null) && !$this->ignoreAskHuman) {
            $result = new ToolCallResult([new ToolCall('toolu_'.\count($this->calledRules), 'ask_human', ['question' => $this->askHumanQuestion])]);
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 200, completionTokens: 40));

            return $result;
        }

        $reply = $this->replies[$ruleId]
            ?? ($this->clearByDefault ? \sprintf('{"ruleId": "%s", "outcome": "clear", "evidence": "", "reason": "Nothing found."}', $ruleId) : null)
            ?? throw new \LogicException(\sprintf('No scripted reply for "%s".', $ruleId));

        if ($reply instanceof \Closure) {
            $reply = $reply($this->userTextOf($input));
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
     * The last user message's text, which a closure reply receives (the review for the guardrail
     * and the rule agents), so one script can answer several reviews differently.
     *
     * @param array<mixed>|string|object $input
     */
    private function userTextOf(array|string|object $input): string
    {
        $messages = \is_array($input) && \is_array($input['messages'] ?? null) ? $input['messages'] : [];
        foreach (array_reverse($messages) as $message) {
            if (!\is_array($message) || 'user' !== ($message['role'] ?? null)) {
                continue;
            }
            $content = $message['content'] ?? '';
            if (\is_array($content)) {
                $content = implode("\n", array_map(static fn ($part): string => \is_array($part) && \is_string($part['text'] ?? null) ? $part['text'] : '', $content));
            }

            return \is_string($content) ? $content : '';
        }

        return '';
    }

    /**
     * @param array<mixed>|string|object $input
     */
    private function ruleIdOf(array|string|object $input): string
    {
        $json = json_encode($input, \JSON_THROW_ON_ERROR);
        if (1 !== preg_match('/(?:RULE|AGENT)_ID: (\w+)/', $json, $match)) {
            throw new \LogicException('The model input carries no RULE_ID / AGENT_ID marker.');
        }

        return $match[1];
    }
}
