<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use App\Evaluation\Enum\Outcome;
use App\Moderation\Dto\TraceEntry;
use App\Moderation\Enum\BorderlineResolution;
use App\Moderation\Enum\DecidedBy;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Turns a report row back into what the moderation timeline (moderate/_trace.html.twig) draws: a
 * ReportedVerdict or a ReportedEscalation, with TraceEntry objects. Evidence and reasons of the
 * violated and borderline rules come from the rule stages of the row's compact trace.
 */
final class ReportedOutcome
{
    /**
     * @param array<string, mixed> $row a report row
     *
     * @return ReportedVerdict|ReportedEscalation|null null for an error row (no outcome to draw) or a row missing who decided or why it escalated
     */
    public static function fromRow(array $row): ReportedVerdict|ReportedEscalation|null
    {
        $outcome = Outcome::tryFrom(self::string($row, 'outcome'));
        $decision = Decision::tryFrom(self::string($row, 'pipelineDecision'));
        $reason = EscalationReason::tryFrom(self::string($row, 'escalationReason'));
        // A suspicious escalation has no provisional decision (older reports recorded "rejected").
        if (EscalationReason::GuardrailSuspicious === $reason) {
            $decision = null;
        } elseif (null === $decision) {
            return null;
        }
        if (null === $outcome || Outcome::Error === $outcome) {
            return null;
        }

        $text = self::string($row, 'text');
        /** @var list<array<string, mixed>> $stages */
        $stages = \is_array($row['trace'] ?? null) ? array_values(array_filter($row['trace'], \is_array(...))) : [];
        $trace = array_map(static fn (array $stage): TraceEntry => self::traceEntry($stage, $text), $stages);
        $violations = self::findings($stages, $row['violatedRules'] ?? []);
        $borderline = self::findings($stages, $row['borderlineRules'] ?? []);

        if (Outcome::Escalated === $outcome) {
            return null === $reason ? null : new ReportedEscalation($decision, $reason, $violations, $borderline, $trace);
        }
        if (null === $decision) {
            return null;
        }

        // An evaluation run never resumes after a human, so a borderline rule stays not reviewed.
        $borderline = array_map(static fn (array $finding): array => [...$finding, 'resolution' => BorderlineResolution::NotReviewed], $borderline);

        $decidedBy = DecidedBy::tryFrom(self::string($row, 'decidedBy'));

        return null === $decidedBy ? null : new ReportedVerdict($decision, $decidedBy, $violations, $borderline, $trace);
    }

    /**
     * @param array<string, mixed> $stage
     */
    private static function traceEntry(array $stage, string $text): TraceEntry
    {
        $prompt = \is_int($stage['promptTokens'] ?? null) ? $stage['promptTokens'] : null;
        $completion = \is_int($stage['completionTokens'] ?? null) ? $stage['completionTokens'] : null;
        $model = \is_string($stage['model'] ?? null) ? $stage['model'] : null;
        $duration = $stage['durationMs'] ?? 0;

        return new TraceEntry(
            stage: self::string($stage, 'stage') ?: 'stage',
            inputSummary: TraceEntry::summarize($text),
            output: (object) (\is_array($stage['output'] ?? null) ? $stage['output'] : []),
            decision: self::string($stage, 'decision'),
            durationMs: \is_int($duration) || \is_float($duration) ? (float) $duration : 0.0,
            tokenUsage: null === $prompt && null === $completion ? null : new TokenUsage(promptTokens: $prompt, completionTokens: $completion, model: $model),
        );
    }

    /**
     * @param list<array<array-key, mixed>> $stages
     *
     * @return list<array{ruleId: string, evidence: string, reason: string}>
     */
    private static function findings(array $stages, mixed $ruleIds): array
    {
        $findings = [];
        foreach (\is_array($ruleIds) ? $ruleIds : [] as $ruleId) {
            $ruleId = \is_scalar($ruleId) ? (string) $ruleId : '';
            $output = [];
            foreach ($stages as $stage) {
                if ($ruleId === ($stage['stage'] ?? null) && \is_array($stage['output'] ?? null)) {
                    $output = $stage['output'];
                }
            }
            $findings[] = ['ruleId' => $ruleId, 'evidence' => self::string($output, 'evidence'), 'reason' => self::string($output, 'reason')];
        }

        return $findings;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }
}
