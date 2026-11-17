<?php

declare(strict_types=1);

namespace App\Support\ShadowBilling;

use App\Support\Memberships\Money;

/**
 * A renewal invoice the import source raised and an import brought (docs/design.md MIG-15, MIG-2), with
 * what it came to and what was paid of it, as the ledger's reader works them out now.
 */
final readonly class SourceRenewal
{
    /**
     * @param  int  $key  The invoice's row key.
     * @param  string  $invoiceId  Its public id.
     * @param  int  $payerKey  The row key of who pays it now.
     * @param  string  $raisedOn  The day the source raised it, `Y-m-d` in the organization's time zone.
     * @param  Money  $beforeTax  What its lines come to before tax.
     * @param  Money  $tax  Its taxes.
     * @param  Money  $total  What it comes to with its taxes.
     * @param  Money  $paid  What was paid of it.
     */
    public function __construct(
        public int $key,
        public string $invoiceId,
        public int $payerKey,
        public string $raisedOn,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
        public Money $paid,
    ) {}
}
