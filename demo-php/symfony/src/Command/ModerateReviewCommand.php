<?php

declare(strict_types=1);

namespace App\Command;

use App\Moderation\EscalationRequired;
use App\Moderation\FinalPassAgreement;
use App\Moderation\FinalPassReview;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Moderation\TraceEntry;
use App\Moderation\Verdict;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:moderate-review', description: 'Moderate a review and print each trace stage and the verdict')]
final readonly class ModerateReviewCommand
{
    public function __construct(
        private ReviewModerator $moderator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument(description: 'The review text; read from stdin when omitted')]
        ?string $review = null,
    ): int {
        $review ??= $this->readStdin($input);
        if ('' === trim($review)) {
            $io->error('Pass the review as an argument or on stdin.');

            return Command::INVALID;
        }

        try {
            $outcome = $this->moderator->moderate($review);
        } catch (ModerationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        foreach ($outcome->trace as $entry) {
            $this->printStage($io, $entry);
        }
        match (true) {
            $outcome instanceof Verdict => $this->printVerdict($io, $outcome),
            $outcome instanceof EscalationRequired => $this->printEscalation($io, $outcome),
            default => throw new \LogicException(\sprintf('Unknown moderation outcome "%s".', $outcome::class)),
        };

        return Command::SUCCESS;
    }

    private function printEscalation(SymfonyStyle $io, EscalationRequired $escalation): void
    {
        $io->section('Escalation required');
        $io->warning('No verdict yet: this review needs a human moderator.');
        $io->definitionList(
            ['Reason' => $escalation->reason->value],
            ['Provisional decision' => $escalation->provisionalDecision->value],
        );
        foreach ($escalation->trace as $entry) {
            if ($entry->output instanceof FinalPassReview && FinalPassAgreement::Disagree === $entry->output->agreement) {
                $io->text(\sprintf('Final pass disagreed: %s', $entry->output->reason));
            }
        }
        foreach ($escalation->violations as $violation) {
            $io->text(\sprintf('Violated %s: "%s" (%s)', $violation->ruleId, $violation->evidence, $violation->reason));
        }
        foreach ($escalation->borderline as $rule) {
            $io->text(\sprintf('Borderline %s: "%s" (%s)', $rule->ruleId, $rule->evidence, $rule->reason));
        }
    }

    private function readStdin(InputInterface $input): string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;

        return (string) stream_get_contents($stream ?? \STDIN);
    }

    private function printStage(SymfonyStyle $io, TraceEntry $entry): void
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

    private function printVerdict(SymfonyStyle $io, Verdict $verdict): void
    {
        $io->section('Verdict');
        $io->definitionList(
            ['Decision' => $verdict->decision->value],
            ['Decided by' => $verdict->decidedBy->value],
        );
        foreach ($verdict->violations as $violation) {
            $io->text(\sprintf('Violated %s: "%s" (%s)', $violation->ruleId, $violation->evidence, $violation->reason));
        }
        foreach ($verdict->borderline as $rule) {
            $io->text(\sprintf('Borderline %s: "%s" (%s; %s)', $rule->ruleId, $rule->evidence, $rule->reason, $rule->resolution->value));
        }
    }
}
