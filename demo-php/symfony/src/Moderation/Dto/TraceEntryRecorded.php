<?php

declare(strict_types=1);

namespace App\Moderation\Dto;

use App\Moderation\ReviewModerator;

/**
 * Dispatched by ReviewModerator as soon as a stage finishes and its TraceEntry is recorded, so a
 * caller can show progress (app:moderate-review prints each stage as it runs, and still shows the
 * stages before a failure) without the pipeline knowing about it.
 */
final readonly class TraceEntryRecorded
{
    public function __construct(
        public TraceEntry $entry,
    ) {
    }
}
