<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

/**
 * Query string of a run's page: which disagreements to list (all when no kind is given).
 */
final readonly class DisagreementQuery
{
    public function __construct(
        public ?Disagreement $kind = null,
    ) {
    }
}
