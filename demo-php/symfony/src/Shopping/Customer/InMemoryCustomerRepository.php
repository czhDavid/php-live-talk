<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use App\Shopping\Enum\Fit;
use App\Shopping\Enum\Size;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The three hard-coded demo customers, one per demo story: a v-neck fan who returned a crew neck as
 * too tight (maya), a crew-neck buyer who owns the dark colors (tom), and a new customer (nina).
 */
#[AsAlias(CustomerRepository::class)]
final class InMemoryCustomerRepository implements CustomerRepository
{
    /** @var array<string, Customer> */
    private readonly array $customers;

    public function __construct()
    {
        $customers = [
            new Customer('maya', 'Maya', Size::M, Fit::Regular, 'Prefers v-necks. Muted, understated colors, no logos.'),
            new Customer('tom', 'Tom', Size::L, Fit::Regular, 'Classic crew necks only. Simple solid colors he can wear to work.'),
            new Customer('nina', 'Nina', Size::S, Fit::Slim, 'Likes bright, cheerful colors. Open to either cut.'),
        ];
        $this->customers = array_column($customers, null, 'id');
    }

    public function get(string $id): Customer
    {
        return $this->customers[$id] ?? throw UnknownCustomerException::withId($id);
    }

    public function all(): array
    {
        return array_values($this->customers);
    }
}
