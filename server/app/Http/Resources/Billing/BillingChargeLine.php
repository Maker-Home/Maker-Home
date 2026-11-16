<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Memberships\Money;

/**
 * One line of the next charge (docs/design.md PAY-32, PAY-70): what it is for, its price before tax, its
 * tax and its total, and the days it pays for.
 */
final readonly class BillingChargeLine
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The public id of what it is for: the membership, the holding, the donation.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $beforeTax  Its price after discounts and before tax.
     * @param  Money  $tax  Its tax.
     * @param  Money  $total  What it comes to.
     * @param  ?string  $termStartsOn  The first day it pays for, `Y-m-d`; null for a line that pays for no days.
     * @param  ?string  $termEndsOn  The last day it pays for, `Y-m-d`; null for a line that pays for no days.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
        public ?string $termStartsOn,
        public ?string $termEndsOn,
    ) {}
}
