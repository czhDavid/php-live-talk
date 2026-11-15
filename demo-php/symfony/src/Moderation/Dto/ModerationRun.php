<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

/**
 * The subject of the `review_moderation` state machine (config/packages/workflow.yaml): where one
 * review is in the pipeline. Part of filling the Symfony AI "fixed pipeline" gap.
 */
final class ModerationRun
{
    public const string AWAITING_HUMAN = 'awaiting_human';

    public function __construct(
        public string $state = 'submitted',
    ) {
    }

    /**
     * A paused run, picked up again when a human resolves its pending review.
     */
    public static function awaitingHuman(): self
    {
        return new self(self::AWAITING_HUMAN);
    }
}
