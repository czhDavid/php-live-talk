<?php

declare(strict_types=1);

namespace App\Shopping\Tool;

use App\Shopping\Customer\CurrentCustomer;
use App\Shopping\Customer\Purchase;
use App\Shopping\Customer\PurchaseHistory;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * No arguments on purpose: the customer comes from CurrentCustomer (which fills a Symfony AI gap),
 * never from the model, so a prompt can't ask for another customer's purchases.
 */
#[AsTool(
    name: 'purchase_history',
    description: 'Lists the current customer\'s past t-shirt purchases, oldest first: date, cut, color, size, price, and whether they kept it or returned it with the reason. Use it to infer their size and to avoid recommending something they already own or returned.',
)]
final readonly class ListPurchaseHistory
{
    public function __construct(
        private CurrentCustomer $currentCustomer,
        private PurchaseHistory $purchaseHistory,
    ) {
    }

    /**
     * @return list<array{date: string, cut: string, color: string, size: string, price: string, kept: bool, return_reason: ?string}>
     */
    public function __invoke(): array
    {
        return array_map(static fn (Purchase $purchase): array => [
            'date' => $purchase->date->format('Y-m-d'),
            'cut' => $purchase->cut->value,
            'color' => $purchase->color->value,
            'size' => $purchase->size->value,
            'price' => (string) $purchase->price,
            'kept' => $purchase->isKept(),
            'return_reason' => $purchase->returnReason,
        ], $this->purchaseHistory->of($this->currentCustomer->get()));
    }
}
