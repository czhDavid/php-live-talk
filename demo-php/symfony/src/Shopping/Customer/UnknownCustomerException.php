<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

/**
 * No customer has the given id.
 */
final class UnknownCustomerException extends \DomainException
{
    public static function withId(string $id): self
    {
        return new self(\sprintf('There is no customer "%s".', $id));
    }
}
