<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

/**
 * Who put the unanswered `ask_human` call at the end of a paused run.
 */
enum PausedBy: string
{
    /** The final-pass agent called ask_human; its execution ended in ExecutionStatus::WaitingForInput. */
    case FinalPassAgent = 'final_pass_agent';
    /**
     * The final pass answered instead of calling ask_human, so the pipeline appended the call itself
     * (the documented fallback: Bedrock rejects a forced tool_choice for Sonnet 5.5). Resuming works the same.
     */
    case Pipeline = 'pipeline';
    /**
     * The guardrail was unsure whether the review is an injection attempt, so the pipeline paused
     * before any policy agent saw the text: no model call, nothing in the message store.
     */
    case Guardrail = 'guardrail';
}
