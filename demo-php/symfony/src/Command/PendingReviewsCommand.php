<?php

declare(strict_types=1);

namespace App\Command;

use App\Moderation\ReviewModerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:pending-reviews', description: 'List the reviews waiting for a human moderator')]
final readonly class PendingReviewsCommand
{
    public function __construct(
        private ReviewModerator $moderator,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $pending = $this->moderator->pendingReviews();
        if ([] === $pending) {
            $io->success('No pending reviews.');

            return Command::SUCCESS;
        }

        $io->title(\sprintf('%d pending %s', \count($pending), 1 === \count($pending) ? 'review' : 'reviews'));
        foreach ($pending as $review) {
            $io->section($review->id);
            ModerationOutput::pending($io, $review);
        }

        return Command::SUCCESS;
    }
}
