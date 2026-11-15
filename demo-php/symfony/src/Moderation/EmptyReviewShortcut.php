<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Moderation\Dto\EmptyReviewFinding;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\Stage;
use App\Moderation\Enum\StageDecision;

/**
 * Approves empty or "no opinion" reviews ("s ničím", "nevybavuji si", "nic mě nenapadá", …)
 * without calling any agent. Deterministic: the whole review must be such a phrase, so a
 * longer review that merely contains one still goes through the rule checks.
 */
final readonly class EmptyReviewShortcut
{
    private const string NO_OPINION = '/^(?:'
        .'|nic|ničím|s ničím|ne|nevím|x|žádné|žádný|žádná|bez komentáře|bez připomínek|není co dodat|nemám co dodat'
        .'|nevybavuji si|nevzpomínám si|nepamatuji si|nepamatuju si'
        .'|nic mě (?:aktuálně |teď |momentálně |zatím |už )?nenapadá'
        .'|nic (?:konkrétního )?mě nenapadá|nenapadá mě nic'
        .'|nemám (?:k tomu )?(?:žádné )?(?:připomínky|názor|výhrady)'
        .')$/u';

    public function check(string $review): TraceEntry
    {
        $start = hrtime(true);
        // Case, punctuation and extra whitespace don't matter: "Nevybavuji si." matches.
        $normalized = mb_strtolower(trim((string) preg_replace(['/[\p{P}\p{S}]+/u', '/\s+/u'], ['', ' '], $review)));
        $empty = 1 === preg_match(self::NO_OPINION, $normalized);

        return TraceEntry::record(
            Stage::EmptyReview->value,
            TraceEntry::summarize($review),
            new EmptyReviewFinding($empty, $empty ? 'The review is empty or states no opinion.' : 'The review has content to check.'),
            ($empty ? StageDecision::Empty : StageDecision::NotEmpty)->value,
            $start,
        );
    }
}
