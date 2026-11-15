<?php

declare(strict_types=1);

namespace App\Command;

use App\Shopping\ConversationExpiredException;
use App\Shopping\ConversationOfAnotherCustomerException;
use App\Shopping\Customer\UnknownCustomerException;
use App\Shopping\ShoppingAssistant;
use App\Shopping\ShoppingAssistantException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:shop:chat', description: 'Send one message to the shopping assistant (a new or a continued conversation) and print its reply, tool calls and conversation id')]
final readonly class ShopChatCommand
{
    public function __construct(private ShoppingAssistant $assistant)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The demo customer to chat as: maya, tom or nina')]
        string $customer,
        #[Argument(description: 'What to ask the assistant, e.g. "Pick me a v-neck t-shirt in M"')]
        string $message,
        #[Option(description: 'Continue the conversation with this id (printed after every reply)')]
        ?string $conversation = null,
    ): int {
        try {
            $turn = $this->assistant->chat($customer, $message, $conversation);
        } catch (UnknownCustomerException|ConversationExpiredException|ConversationOfAnotherCustomerException|ShoppingAssistantException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->section(\sprintf('Tool calls (%d)', \count($turn->toolCalls)));
        foreach ($turn->toolCalls as $i => $call) {
            $io->writeln(\sprintf('<info>%d. %s</info>(%s)', $i + 1, $call->name, json_encode($call->arguments, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)));
            $io->writeln(null === $call->error
                ? '   → '.($call->result ?? '(no result)')
                : '   <error>✗ '.$call->error.'</error>');
        }

        $io->section('Reply');
        $io->writeln($turn->reply);

        $io->newLine();
        $io->writeln(\sprintf('Conversation: %s (continue with --conversation=%1$s)', $turn->conversationId));

        return Command::SUCCESS;
    }
}
