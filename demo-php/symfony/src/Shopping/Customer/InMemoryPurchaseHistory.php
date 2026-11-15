<?php

declare(strict_types=1);

namespace App\Shopping\Customer;

use App\Shopping\Enum\Color;
use App\Shopping\Enum\Cut;
use App\Shopping\Enum\Size;
use App\Shopping\Price;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The demo customers' hard-coded purchases, designed around the demo stories (see InMemoryCatalog
 * for the matching sold-out variants):
 * - maya kept a navy and a grey v-neck in M and returned a white crew neck as too tight, so she should
 *   get a v-neck in M in a color she doesn't own (the green v-neck is sold out in M);
 * - tom owns navy, black and grey crew necks in L, so the obvious next pick for work is white, which is
 *   sold out in L (green is in stock);
 * - nina is new and has no purchases.
 */
#[AsAlias(PurchaseHistory::class)]
final class InMemoryPurchaseHistory implements PurchaseHistory
{
    /** @var array<string, list<Purchase>> */
    private readonly array $purchases;

    public function __construct()
    {
        $this->purchases = [
            'maya' => [
                new Purchase(new \DateTimeImmutable('2025-03-14'), Cut::VNeck, Color::Navy, Size::M, new Price(2490)),
                new Purchase(new \DateTimeImmutable('2025-06-02'), Cut::ClassicCrew, Color::White, Size::M, new Price(1990), 'Too tight across the chest and shoulders.'),
                new Purchase(new \DateTimeImmutable('2025-09-21'), Cut::VNeck, Color::Grey, Size::M, new Price(2490)),
            ],
            'tom' => [
                new Purchase(new \DateTimeImmutable('2024-11-08'), Cut::ClassicCrew, Color::Navy, Size::L, new Price(1990)),
                new Purchase(new \DateTimeImmutable('2025-02-19'), Cut::ClassicCrew, Color::Black, Size::L, new Price(1990)),
                new Purchase(new \DateTimeImmutable('2025-08-30'), Cut::ClassicCrew, Color::Grey, Size::L, new Price(1990)),
            ],
        ];
    }

    public function of(Customer $customer): array
    {
        return $this->purchases[$customer->id] ?? [];
    }
}
