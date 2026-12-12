<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\LineTerm;

/**
 * One thing billed to a payer, as its part answers it for the account page (docs/design.md PAY-32): what
 * it is, its present term, how it stands, the last day paid for, the next day it falls due and the next day
 * it is charged its price, which free months may put later (PAY-73). Every fact
 * is the owning part's, worked out when asked.
 */
final readonly class BilledThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it is billed as.
     * @param  string  $forId  The public id of the thing: the membership, the holding, the donation.
     * @param  string  $description  What it is, for the payer.
     * @param  ?LineTerm  $term  Its present term, where it is billed by term.
     * @param  string  $state  How it stands, in its part's words for the payer: in good standing, in its
     *                         grace period, ending.
     * @param  ?string  $paidThrough  The last day paid for, `Y-m-d`; null where nothing is paid yet.
     * @param  ?string  $nextDueDate  The next day it falls due, `Y-m-d`; null where it falls due no more.
     * @param  ?string  $nextChargeDate  The next day it is charged its price, `Y-m-d`: the day it falls due, or
     *                                   later where free months cover the terms before it; null where it is
     *                                   charged no more.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $description,
        public ?LineTerm $term,
        public string $state,
        public ?string $paidThrough,
        public ?string $nextDueDate,
        public ?string $nextChargeDate,
    ) {}
}
