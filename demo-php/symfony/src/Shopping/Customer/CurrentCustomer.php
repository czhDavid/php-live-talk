<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Fills a Symfony AI gap (1.0.0-BETA1): a tool only gets the arguments the model supplies
 * (ToolboxInterface::execute(ToolCall) has no other input), so the caller can't pass context such as
 * the current customer to it. Letting the model pass the customer id would let a prompt read another
 * customer's data. ShoppingAssistant sets the customer here before calling the agent; the
 * purchase_history tool and the memory provider read it from here. Reset between requests.
 * Remove it once Symfony AI passes caller context to tools.
 */
final class CurrentCustomer implements ResetInterface
{
    private ?Customer $customer = null;

    public function set(Customer $customer): void
    {
        $this->customer = $customer;
    }

    public function get(): Customer
    {
        return $this->customer ?? throw new \LogicException('No current customer: ShoppingAssistant sets it before calling the agent.');
    }

    public function reset(): void
    {
        $this->customer = null;
    }
}
