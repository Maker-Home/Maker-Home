<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Ledger\LedgerPriceChange;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;

/**
 * One line of the next charge (PAY-32, PAY-70, PAY-73): what it is for, its price before tax
 * and how it was reached, its tax, each of its taxes by name, its total, and the days it pays for.
 */
#[Example(['type' => 'membershipTerm', 'forId' => 'Bs5kD8tL', 'words' => 'Individual membership, one month', 'termStartsOn' => '2030-06-15', 'termEndsOn' => '2030-07-14'])]
final readonly class BillingChargeLine
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The public id of what it is for: the membership, the holding, the donation.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $beforeTax  Its price after discounts and before tax.
     * @param  list<LedgerPriceChange>  $priceChanges  How its price was reached from its list price, in the order the rules ran: a discount, a free month; empty where none applies.
     * @param  Money  $tax  Its tax.
     * @param  list<BillingChargeTax>  $taxes  Its taxes by name, in the order an invoice's line keeps them, which add up to its tax; empty where none applies.
     * @param  Money  $total  What it comes to.
     * @param  ?string  $termStartsOn  The first day it pays for, `Y-m-d`; null for a line that pays for no days.
     * @param  ?string  $termEndsOn  The last day it pays for, `Y-m-d`; null for a line that pays for no days, and for a membership's first term that waits for a program, whose days count from the day it starts (MEM-24).
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $beforeTax,
        public array $priceChanges,
        public Money $tax,
        public array $taxes,
        public Money $total,
        public ?string $termStartsOn,
        public ?string $termEndsOn,
    ) {}
}
