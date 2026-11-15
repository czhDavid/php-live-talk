<?php

declare(strict_types=1);

namespace App\Command;

use App\Moderation\HumanReview\HumanDecision;
use App\Moderation\HumanReview\HumanRuleDecision;
use App\Moderation\HumanReview\PendingReviewException;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:resolve-review', description: 'Resolve a pending review as the human moderator and resume its run')]
final readonly class ResolveReviewCommand
{
    public function __construct(
        private ReviewModerator $moderator,
    ) {
    }

    /**
     * @param list<string> $rule
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The pending review id (see app:pending-reviews)')]
        string $id,
        #[Option(description: 'Approve the whole review')]
        bool $approve = false,
        #[Option(description: 'Reject the whole review')]
        bool $reject = false,
        #[Option(description: 'Decide one borderline rule, as <rule id>=violated|clear; repeat for each borderline rule')]
        array $rule = [],
        #[Option(description: 'An optional note for the record')]
        ?string $note = null,
    ): int {
        if (1 !== (int) $approve + (int) $reject + (int) ([] !== $rule)) {
            $io->error('Pass exactly one of --approve, --reject or --rule=<rule id>=violated|clear (one per borderline rule).');

            return Command::INVALID;
        }

        try {
            $decision = match (true) {
                $approve => HumanDecision::approve($note),
                $reject => HumanDecision::reject($note),
                default => HumanDecision::perRule(self::parseRules($rule), $note),
            };
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        try {
            $verdict = $this->moderator->resolve($id, $decision);
        } catch (PendingReviewException|ModerationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        foreach (\array_slice($verdict->trace, -2) as $entry) {
            ModerationOutput::stage($io, $entry);
        }
        ModerationOutput::verdict($io, $verdict);

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $options
     *
     * @return array<string, HumanRuleDecision>
     */
    private static function parseRules(array $options): array
    {
        $rules = [];
        foreach ($options as $option) {
            $parts = explode('=', $option, 2);
            $decision = HumanRuleDecision::tryFrom($parts[1] ?? '');
            if (null === $decision || '' === $parts[0]) {
                throw new \InvalidArgumentException(\sprintf('Invalid --rule "%s": use <rule id>=violated or <rule id>=clear.', $option));
            }
            $rules[$parts[0]] = $decision;
        }

        return $rules;
    }
}
