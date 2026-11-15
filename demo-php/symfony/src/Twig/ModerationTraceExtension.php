<?php

declare(strict_types=1);

namespace App\Twig;

use App\Evaluation\Enum\Outcome;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\FinalPassAgreement;
use App\Moderation\Enum\GuardrailOutcome;
use App\Moderation\Enum\RuleEngine;
use App\Moderation\Enum\RuleOutcome;
use App\Moderation\Enum\Stage;
use App\Moderation\Enum\StageDecision;
use App\Moderation\Enum\StageKind;
use App\Moderation\RuleCheck\LayaRuleScore;
use App\Moderation\TraceEntry;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Turns a moderation trace into what the moderate page draws.
 *
 * Generic on purpose: any stage the pipeline records is drawn as stage name + output + decision.
 * Stage names only pick a styling hint and a label; an unknown stage still renders.
 */
final class ModerationTraceExtension
{
    /** Decision badge colours, by the enums the decisions come from. Anything else is neutral. */
    private const array TONES = [
        'ok' => [RuleOutcome::Clear, GuardrailOutcome::Clean, Decision::Approved, FinalPassAgreement::Agree, StageDecision::Empty, StageDecision::NotEmpty, Outcome::Approved],
        'warn' => [RuleOutcome::Borderline, GuardrailOutcome::Suspicious, StageDecision::Waiting, Outcome::Escalated],
        'bad' => [RuleOutcome::Violated, GuardrailOutcome::Injection, Decision::Rejected, FinalPassAgreement::Disagree, Outcome::Rejected],
    ];

    /**
     * Groups the trace into timeline steps: consecutive rule checks share one step (a grid of
     * cards), every other stage is its own step, in trace order.
     *
     * @param list<TraceEntry> $trace
     *
     * @return list<array{kind: string, entries: non-empty-list<TraceEntry>}>
     */
    #[AsTwigFilter('trace_timeline')]
    public function timeline(array $trace): array
    {
        $steps = [];
        foreach ($trace as $entry) {
            $kind = $this->stageKind($entry->stage);
            $last = array_key_last($steps);
            if (StageKind::Rule->value === $kind && null !== $last && StageKind::Rule->value === $steps[$last]['kind']) {
                $steps[$last]['entries'][] = $entry;
                continue;
            }
            $steps[] = ['kind' => $kind, 'entries' => [$entry]];
        }

        return $steps;
    }

    /**
     * Styling hint for a stage name: a StageKind value (guardrail, shortcut, rule, human, final, or the generic "stage").
     */
    #[AsTwigFunction('stage_kind')]
    public function stageKind(string $stage): string
    {
        return Stage::kindOf($stage)->value;
    }

    /**
     * Which rule engine produced a step's rule checks: a RuleEngine value, read from the outputs,
     * so a saved trace (pending review, evaluation example) is labelled correctly too.
     *
     * @param list<TraceEntry> $entries
     */
    #[AsTwigFilter('rule_engine')]
    public function ruleEngine(array $entries): string
    {
        $laya = [] !== $entries && array_all($entries, static fn (TraceEntry $entry): bool => $entry->output instanceof LayaRuleScore);

        return ($laya ? RuleEngine::Laya : RuleEngine::Agents)->value;
    }

    /**
     * Colour of a decision badge: ok, warn, bad or neutral.
     */
    #[AsTwigFilter('decision_tone')]
    public function decisionTone(string $decision): string
    {
        $decision = strtolower($decision);
        foreach (self::TONES as $tone => $decisions) {
            foreach ($decisions as $case) {
                if ($case->value === $decision) {
                    return $tone;
                }
            }
        }

        return 'neutral';
    }

    /**
     * The public properties of a stage output as display strings, whatever the output class.
     *
     * @return array<string, string>
     */
    #[AsTwigFilter('output_fields')]
    public function outputFields(object $output): array
    {
        $fields = [];
        foreach ((new \ReflectionObject($output))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isInitialized($output)) {
                $fields[$property->getName()] = self::display($property->getValue($output));
            }
        }

        return $fields;
    }

    private static function display(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'yes' : 'no',
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \UnitEnum => $value->name,
            \is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => json_encode(
                \is_object($value) ? get_object_vars($value) : $value,
                \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT | \JSON_PARTIAL_OUTPUT_ON_ERROR,
            ) ?: '',
        };
    }
}
