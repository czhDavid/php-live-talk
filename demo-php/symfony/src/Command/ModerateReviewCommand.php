<?php

declare(strict_types=1);

namespace App\Command;

use App\Moderation\HumanReview\PendingReview;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Moderation\TraceEntryRecorded;
use App\Moderation\Verdict;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AsCommand(name: 'app:moderate-review', description: 'Moderate a review and print each trace stage and the verdict')]
final readonly class ModerateReviewCommand
{
    public function __construct(
        private ReviewModerator $moderator,
        private EventDispatcherInterface $events,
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

        // Each stage is printed as soon as it has run, so the stages before a failure are shown too.
        $printStage = static function (TraceEntryRecorded $event) use ($io): void {
            ModerationOutput::stage($io, $event->entry);
        };
        $this->events->addListener(TraceEntryRecorded::class, $printStage);
        try {
            $outcome = $this->moderator->moderate($review);
        } catch (ModerationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->events->removeListener(TraceEntryRecorded::class, $printStage);
        }

        $outcome instanceof Verdict ? ModerationOutput::verdict($io, $outcome) : $this->printPending($io, $outcome);

        return Command::SUCCESS;
    }

    private function printPending(SymfonyStyle $io, PendingReview $pending): void
    {
        $io->section('Waiting for human');
        $io->warning('No verdict yet: the run is paused until a human moderator decides.');
        ModerationOutput::pending($io, $pending);
    }

    private function readStdin(InputInterface $input): string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;

        return (string) stream_get_contents($stream ?? \STDIN);
    }
}
