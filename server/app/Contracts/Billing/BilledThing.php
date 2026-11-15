<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Ledger\LineTerm;

/**
 * One thing billed to a payer, as its part answers it for the account page (docs/design.md PAY-32): what
 * it is, its present term, how it stands, the last day paid for and the next day it falls due. Every fact
 * is the owning part's, worked out when asked.
 */
final readonly class BilledThing
{
    /**
     * @param  InvoiceLineKind  $kind  The kind of line it is billed as.
     * @param  string  $forId  The public id of the thing: the membership, the holding, the donation.
     * @param  string  $words  What it is, for the payer.
     * @param  ?LineTerm  $term  Its present term, where it is billed by term.
     * @param  string  $state  How it stands, in its part's words for the payer: in good standing, in its
     *                         grace period, ending.
     * @param  ?string  $paidThrough  The last day paid for, `Y-m-d`; null where nothing is paid yet.
     * @param  ?string  $nextDueOn  The next day it falls due, `Y-m-d`; null where it falls due no more.
     */
    public function __construct(
        public InvoiceLineKind $kind,
        public string $forId,
        public string $words,
        public ?LineTerm $term,
        public string $state,
        public ?string $paidThrough,
        public ?string $nextDueOn,
    ) {}
}
