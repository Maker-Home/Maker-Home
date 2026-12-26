<?php

declare(strict_types=1);

namespace App\Http\Resources\ShadowBilling;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The renewal invoice the import source raised, as an import brought it (MIG-15, MIG-40):
 * the day it was raised, what it came to before tax, its tax as its own amount, its total and what was
 * paid of it.
 */
#[Example(['invoiceId' => 'Zr2gY6nB', 'raisedOn' => '2030-05-15'])]
final readonly class ShadowChargeCharged
{
    /**
     * @param  PublicId  $invoiceId  The invoice, as it is kept here.
     * @param  string  $raisedOn  The day the source raised it, `Y-m-d` in the organization's time zone.
     * @param  Money  $beforeTax  What its lines come to before tax.
     * @param  Money  $tax  Its taxes.
     * @param  Money  $total  What it comes to with its taxes.
     * @param  Money  $paid  What was paid of it.
     */
    public function __construct(
        public PublicId $invoiceId,
        public string $raisedOn,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
        public Money $paid,
    ) {}
}
