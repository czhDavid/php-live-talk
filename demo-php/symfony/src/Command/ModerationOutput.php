<?php

declare(strict_types=1);

namespace App\Command;

use App\Moderation\Dto\BorderlineRule;
use App\Moderation\Dto\FinalPassReview;
use App\Moderation\Dto\PendingReview;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Dto\Verdict;
use App\Moderation\Enum\DecidedBy;
use App\Moderation\Enum\FinalPassAgreement;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console rendering shared by the moderation commands: trace stages, verdicts, pending reviews.
 */
final class ModerationOutput
{
    public static function stage(SymfonyStyle $io, TraceEntry $entry): void
    {
        $io->section(\sprintf('Stage: %s', $entry->stage));
        $io->definitionList(
            ['Input' => $entry->inputSummary],
            ['Output' => (string) json_encode($entry->output, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)],
            ['Decision' => $entry->decision],
            ['Duration' => \sprintf('%.0f ms', $entry->durationMs)],
            ['Tokens' => null === $entry->tokenUsage
                ? 'n/a'
                : \sprintf('%d in / %d out', $entry->tokenUsage->getPromptTokens() ?? 0, $entry->tokenUsage->getCompletionTokens() ?? 0)],
        );
    }

    public static function verdict(SymfonyStyle $io, Verdict $verdict): void
    {
        $io->section('Verdict');
        $io->definitionList(
            ['Decision' => $verdict->decision->value],
            ['Decided by' => $verdict->decidedBy->value],
        );
        foreach ($verdict->violations as $violation) {
            $io->text(\sprintf('Violated %s: %s(%s)', $violation->ruleId, self::quoted($violation->evidence), $violation->reason));
        }
        foreach ($verdict->borderline as $rule) {
            $io->text(\sprintf('Borderline %s: %s(%s; %s)', $rule->ruleId, self::quoted($rule->evidence), $rule->reason, $rule->resolution->value));
        }
        $last = [] === $verdict->trace ? null : $verdict->trace[\count($verdict->trace) - 1];
        if (DecidedBy::Human === $verdict->decidedBy && $last?->output instanceof FinalPassReview && FinalPassAgreement::Disagree === $last->output->agreement) {
            $io->note(\sprintf('The final pass disagreed with the human decision (recorded, not applied): %s', $last->output->reason));
        }
    }

    /**
     * What a human moderator needs to decide a pending review.
     */
    public static function pending(SymfonyStyle $io, PendingReview $pending): void
    {
        $io->definitionList(
            ['Pending review' => $pending->id],
            ['Waiting since' => $pending->createdAt->format('Y-m-d H:i:s')],
            ['Reason' => $pending->reason->value],
            ['Provisional decision' => $pending->provisionalDecision->value ?? 'none (no policy agent saw the review)'],
            ['Question' => $pending->question],
            ['Review' => $pending->review],
        );
        if (null !== $disagreement = $pending->finalPassDisagreement()) {
            $io->text(\sprintf('Final pass disagreed: %s', $disagreement));
        }
        if (null !== $suspicious = $pending->suspiciousGuardrailFinding()) {
            $io->text(\sprintf('Guardrail suspicious: %s', (string) json_encode($suspicious, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
        }
        foreach ($pending->violations as $violation) {
            $io->text(\sprintf('Violated %s: %s(%s)', $violation->ruleId, self::quoted($violation->evidence), $violation->reason));
        }
        foreach ($pending->borderline as $rule) {
            $io->text(\sprintf('Borderline %s: %s(%s)', $rule->ruleId, self::quoted($rule->evidence), $rule->reason));
        }
        $io->text(self::resolveHint($pending));
    }

    private static function resolveHint(PendingReview $pending): string
    {
        $perRule = implode(' ', array_map(static fn (BorderlineRule $rule): string => \sprintf('--rule=%s=violated|clear', $rule->ruleId), $pending->borderline));

        return \sprintf(
            'Resolve with: bin/console app:resolve-review %s --approve|--reject%s [--note=...]',
            $pending->id,
            '' === $perRule ? '' : ', or '.$perRule,
        );
    }

    /**
     * The evidence in quotes plus a space, or nothing when a rule checker quotes none (Laya).
     */
    private static function quoted(string $evidence): string
    {
        return '' === $evidence ? '' : \sprintf('"%s" ', $evidence);
    }
}
