<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\HumanReview\AskHuman;
use App\Moderation\HumanReview\HumanReviewRequest;
use App\Moderation\HumanReview\PausedBy;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The final-pass agent (`final_pass` in ai.yaml): reviews the whole review with every rule finding,
 * and is where a run pauses for a human moderator.
 *
 * Pausing uses Symfony AI's paused execution: the agent has no `tools:`, so when it is called with
 * the `ask_human` tool and forced to call it, nothing executes the call and the execution ends in
 * ExecutionStatus::WaitingForInput. Resuming sends the human decision as the answer to that call.
 */
final readonly class FinalPass
{
    public const string STAGE = 'final_pass';
    public const string HUMAN_REVIEW_STAGE = 'human_review';

    public function __construct(
        #[Autowire(service: 'ai.agent.final_pass')]
        private AgentInterface $agent,
    ) {
    }

    /**
     * The automatic path: agree or disagree with the provisional decision.
     *
     * @param list<RuleFinding> $findings
     *
     * @return array{FinalPassReview, TraceEntry}
     */
    public function review(string $review, Decision $provisional, array $findings): array
    {
        $start = hrtime(true);
        $execution = $this->call(new MessageBag(Message::ofUser(self::input($review, $provisional, $findings))), [
            'response_format' => FinalPassReview::class,
        ]);

        return $this->reviewEntry($execution, $start, \sprintf('%s | provisional: %s, %d findings', TraceEntry::summarize($review), $provisional->value, \count($findings)));
    }

    /**
     * Pauses the run for a human moderator: the final pass calls `ask_human`, and the call is left
     * unanswered. The returned message bag (ending in that tool call) is what gets saved.
     *
     * The app has already decided to escalate, so the pause must not depend on the model. A forced
     * `tool_choice` would guarantee the call, but Bedrock rejects "tool" and "any" for Sonnet 5.5
     * ("not supported for this model", with any thinking setting). So the call uses "auto" with an
     * explicit instruction, and if the final pass answers anyway, the pipeline appends the
     * `ask_human` call itself (PausedBy::Pipeline). Resuming is the same either way.
     *
     * @param list<RuleFinding> $findings empty when the rule checks did not run
     * @param string            $why      why a human is needed; also the question if the pipeline has to ask
     *
     * @return array{MessageBag, TraceEntry}
     */
    public function askHuman(string $review, Decision $provisional, array $findings, EscalationReason $reason, string $why): array
    {
        $start = hrtime(true);
        $input = new MessageBag(Message::ofUser(\sprintf(
            "%s\n\n## Why a human moderator is needed\n%s\n\nCall the `ask_human` tool now. Don't answer yourself.",
            self::input($review, $provisional, $findings),
            $why,
        )));
        $execution = $this->call($input, [
            'tools' => [AskHuman::tool()],
            'tool_choice' => ['type' => 'auto'],
        ]);

        try {
            $execution->getResult();
            $pending = $execution->isSuspended() ? $execution->getPendingToolCalls()[0] : null;
            if (null !== $pending && AskHuman::NAME === $pending->getName()) {
                [$toolCall, $messages, $pausedBy] = [$pending, $execution->getMessages(), PausedBy::FinalPassAgent];
            } else {
                // Fallback: the final pass answered (or called something else), so pause at pipeline level.
                $toolCall = new ToolCall('ask_human_'.$input->getId()->toBase58(), AskHuman::NAME, ['question' => $why]);
                $messages = $input->with(Message::ofAssistant(new ToolCallResult([$toolCall])));
                $pausedBy = PausedBy::Pipeline;
            }
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure('Final pass (asking a human)', $e);
        }

        $question = $toolCall->getArguments()['question'] ?? null;
        $tokenUsage = $execution->getMetadata()->get('token_usage');

        return [$messages, new TraceEntry(
            stage: self::HUMAN_REVIEW_STAGE,
            inputSummary: \sprintf('%s | %s', TraceEntry::summarize($review), $reason->value),
            output: new HumanReviewRequest($reason, \is_string($question) && '' !== trim($question) ? $question : $why, $pausedBy),
            decision: 'waiting',
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null,
        )];
    }

    /**
     * Resumes a paused run: the human decision answers the pending `ask_human` call, and the final
     * pass judges the resulting decision. Its judgement is only recorded; the human decides.
     *
     * @return array{FinalPassReview, TraceEntry}
     */
    public function resume(MessageBag $paused, string $humanAnswer, string $inputSummary): array
    {
        $start = hrtime(true);
        $toolCall = $paused->isLastMessageFrom(Role::Assistant) ? ($paused->latestAs(Role::Assistant)->getToolCalls()[0] ?? null) : null;
        if (null === $toolCall || AskHuman::NAME !== $toolCall->getName()) {
            throw new ModerationException('The paused run has no pending ask_human call to answer.');
        }

        $execution = $this->call($paused->with(Message::ofToolCall($toolCall, $humanAnswer)), [
            // Anthropic rejects tool_use blocks without the tool definitions, so the tool is sent again,
            // but the final pass must answer now rather than ask again.
            'tools' => [AskHuman::tool()],
            'tool_choice' => ['type' => 'none'],
            'response_format' => FinalPassReview::class,
        ]);

        return $this->reviewEntry($execution, $start, $inputSummary);
    }

    /**
     * Plain-text sections rather than JSON: the injection input processor is attached to every agent
     * and treats JSON keys such as `{"outcome":` in user content as a blatant injection.
     *
     * @param list<RuleFinding> $findings
     */
    private static function input(string $review, Decision $provisional, array $findings): string
    {
        $lines = [];
        foreach ($findings as $finding) {
            $lines[] = RuleOutcome::Clear === $finding->outcome
                ? \sprintf('- %s: clear. Reason: %s', $finding->ruleId, $finding->reason)
                : \sprintf('- %s: %s. Evidence: "%s". Reason: %s', $finding->ruleId, $finding->outcome->value, $finding->evidence, $finding->reason);
        }

        return \sprintf(
            "## Review\n<review>\n%s\n</review>\n\n## Provisional decision\n%s\n\n## Rule findings\n%s",
            $review,
            $provisional->value,
            [] === $lines ? '(none: the rule checks did not run)' : implode("\n", $lines),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function call(MessageBag $messages, array $options): ExecutionInterface
    {
        try {
            return $this->agent->call($messages, $options);
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure('Final pass', $e);
        }
    }

    /**
     * @return array{FinalPassReview, TraceEntry}
     */
    private function reviewEntry(ExecutionInterface $execution, int $start, string $inputSummary): array
    {
        try {
            $finalPass = $execution->asObject(FinalPassReview::class);
            $tokenUsage = $execution->getMetadata()->get('token_usage');
        } catch (\Throwable $e) {
            throw ModerationException::fromAgentFailure('Final pass', $e);
        }

        return [$finalPass, new TraceEntry(
            stage: self::STAGE,
            inputSummary: $inputSummary,
            output: $finalPass,
            decision: $finalPass->agreement->value,
            durationMs: (hrtime(true) - $start) / 1e6,
            tokenUsage: $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null,
        )];
    }
}
