<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

/**
 * The store's customers. Read-only.
 */
interface CustomerRepository
{
    /**
     * @throws UnknownCustomerException
     */
    public function get(string $id): Customer;

    /**
     * @return list<Customer>
     */
    public function all(): array;
}
