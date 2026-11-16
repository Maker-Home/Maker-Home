<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Contracts\Purchases\PurchaseType;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Support\Ledger\PricedLine;

/**
 * A purchase as its type's part is shown it ({@see PurchaseType}): the record, the buyer where one is on
 * record, what was typed, its lines as priced, and what completing it made. What was typed is null once
 * the purchase is completed and its details are deleted.
 */
final readonly class PurchaseFacts
{
    /**
     * @param  Purchase  $purchase  The record.
     * @param  ?Person  $buyer  The buyer on record; null for one not on record yet.
     * @param  ?PurchaseDetails  $details  What was typed; null once deleted.
     * @param  list<PricedLine>  $lines  Its lines as priced, in order.
     * @param  list<PurchaseMadeItem>  $made  What completing it made; empty until then.
     */
    public function __construct(
        public Purchase $purchase,
        public ?Person $buyer,
        public ?PurchaseDetails $details,
        public array $lines,
        public array $made = [],
    ) {}

    /**
     * The type's own typed details, as its part kept them; empty once deleted.
     *
     * @return array<string, mixed>
     */
    public function typed(): array
    {
        return $this->details === null ? [] : $this->details->typed;
    }
}
