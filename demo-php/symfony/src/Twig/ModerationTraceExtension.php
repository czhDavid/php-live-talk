<?php

declare(strict_types=1);

namespace App\Twig;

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
    private const array TONES = [
        'ok' => ['clear', 'clean', 'approved', 'agree', 'empty', 'not_empty'],
        'warn' => ['borderline', 'suspicious', 'pending', 'waiting', 'waiting_for_human', 'escalated'],
        'bad' => ['violated', 'injection', 'rejected', 'disagree', 'blocked'],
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
            if ('rule' === $kind && null !== $last && 'rule' === $steps[$last]['kind']) {
                $steps[$last]['entries'][] = $entry;
                continue;
            }
            $steps[] = ['kind' => $kind, 'entries' => [$entry]];
        }

        return $steps;
    }

    /**
     * Styling hint for a stage name: guardrail, shortcut, rule, human, final, or the generic "stage".
     */
    #[AsTwigFunction('stage_kind')]
    public function stageKind(string $stage): string
    {
        return match (true) {
            str_starts_with($stage, 'rule') => 'rule',
            str_contains($stage, 'guardrail'), str_contains($stage, 'injection') => 'guardrail',
            str_contains($stage, 'empty') => 'shortcut',
            str_contains($stage, 'human') => 'human',
            str_contains($stage, 'final') => 'final',
            default => 'stage',
        };
    }

    /**
     * Colour of a decision badge: ok, warn, bad or neutral.
     */
    #[AsTwigFilter('decision_tone')]
    public function decisionTone(string $decision): string
    {
        $decision = strtolower($decision);
        foreach (self::TONES as $tone => $decisions) {
            if (\in_array($decision, $decisions, true)) {
                return $tone;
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
