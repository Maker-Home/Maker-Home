<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Contracts\Purchases\PurchaseType;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Support\Ledger\PricedLine;

/**
 * A purchase as its type's part is shown it ({@see PurchaseType}): the record, the buyer where one is on
 * record, what was typed, its own lines as priced, what completing it made, and the donation the buyer added
 * to it (PAY-18), which is no line of its type's. What was typed is null once the purchase is completed and
 * its details are deleted.
 */
final readonly class PurchaseContext
{
    /**
     * @param  Purchase  $purchase  The record.
     * @param  ?Person  $buyer  The buyer on record; null for one not on record yet.
     * @param  ?PurchaseDetails  $details  What was typed; null once deleted.
     * @param  list<PricedLine>  $lines  Its type's own lines as priced, in order: the donation added aside.
     * @param  list<PurchaseMadeItem>  $made  What completing it made; empty until then.
     * @param  ?PricedLine  $donation  The donation line the buyer added, as priced, which comes after its own
     *                                 lines; null for none.
     */
    public function __construct(
        public Purchase $purchase,
        public ?Person $buyer,
        public ?PurchaseDetails $details,
        public array $lines,
        public array $made = [],
        public ?PricedLine $donation = null,
    ) {}

    /**
     * Every line of the purchase as priced, in the order it is invoiced: its own, then the donation added.
     *
     * @return list<PricedLine>
     */
    public function allLines(): array
    {
        return $this->donation === null ? $this->lines : [...$this->lines, $this->donation];
    }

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
