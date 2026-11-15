<?php

declare(strict_types=1);

namespace App\Moderation\HumanReview;

use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * The `ask_human` tool the final pass gets per call when a review needs a human moderator.
 *
 * It is never executed: the `final_pass` agent has no `tools:` (no toolbox, so no tool executor),
 * so Symfony AI leaves the call unanswered and the run ends in ExecutionStatus::WaitingForInput.
 * The human decision is later sent as the answer to that tool call, which resumes the run.
 */
final class AskHuman
{
    public const string NAME = 'ask_human';

    public static function tool(): Tool
    {
        return new Tool(
            new ExecutionReference(self::class),
            self::NAME,
            'Hand the review to a human moderator. The answer is the moderator\'s decision, which is authoritative.',
            [
                'type' => 'object',
                'properties' => [
                    'question' => [
                        'type' => 'string',
                        'description' => 'A short question for the human moderator naming the uncertain points (rules and quoted text) they need to decide.',
                    ],
                ],
                'required' => ['question'],
                'additionalProperties' => false,
            ],
        );
    }
}
