<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

/**
 * Past purchases per customer. Read-only.
 */
interface PurchaseHistory
{
    /**
     * The customer's purchases, oldest first. Empty for a customer who never bought anything.
     *
     * @return list<Purchase>
     */
    public function of(Customer $customer): array;
}
