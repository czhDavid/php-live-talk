<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\Memory\Memory;
use Symfony\AI\Agent\Memory\MemoryProviderInterface;

/**
 * The current customer's profile and style preferences as agent memory. Wired through the
 * shopping_assistant agent's `memory:` option in ai.yaml; Symfony AI's MemoryInputProcessor puts it
 * in front of the system prompt on every call.
 */
final readonly class CustomerMemoryProvider implements MemoryProviderInterface
{
    public function __construct(private CurrentCustomer $currentCustomer)
    {
    }

    public function load(Input $input): array
    {
        return [new Memory($this->memoryOf($this->currentCustomer->get()))];
    }

    /**
     * The memory text the agent gets for this customer, also shown on the chat page.
     */
    public function memoryOf(Customer $customer): string
    {
        return implode(\PHP_EOL, [
            '## Current customer',
            'Name: '.$customer->displayName,
            'T-shirt size: '.$customer->size->value,
            'Fit: '.$customer->fit->value,
            'Style preferences: '.$customer->stylePreferences,
        ]);
    }
}
