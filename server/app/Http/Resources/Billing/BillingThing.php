<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Contracts\Billing\BilledThing;
use App\Enums\Ledger\InvoiceLineType;

/**
 * One thing billed to a payer (docs/design.md PAY-32): a membership, a service, a recurring donation, with
 * its present term, how it stands, the last day paid for and the day it next falls due.
 */
final readonly class BillingThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it is billed as.
     * @param  string  $forId  The public id of the thing.
     * @param  string  $words  What it is, for the payer.
     * @param  ?string  $termStartsOn  The first day of its present term, `Y-m-d`; null where it is not billed by term or has none yet.
     * @param  ?string  $termEndsOn  The last day of its present term, `Y-m-d`; null where it is not billed by term or has none yet.
     * @param  string  $state  How it stands, in its part's words for the payer.
     * @param  ?string  $paidThrough  The last day paid for, `Y-m-d`; null where nothing is paid yet.
     * @param  ?string  $nextDueOn  The next day it falls due, `Y-m-d`; null where it falls due no more.
     * @param  bool  $renewsByInvoice  Whether it is invoiced on that day and paid by hand, never charged to the saved method.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public ?string $termStartsOn,
        public ?string $termEndsOn,
        public string $state,
        public ?string $paidThrough,
        public ?string $nextDueOn,
        public bool $renewsByInvoice,
    ) {}

    /**
     * The answer for a thing as its part answered it.
     *
     * @param  BilledThing  $thing  The thing.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice.
     */
    public static function of(BilledThing $thing, bool $renewsByInvoice): self
    {
        return new self($thing->type, $thing->forId, $thing->words, $thing->term?->startsOn, $thing->term?->endsOn, $thing->state, $thing->paidThrough, $thing->nextDueOn, $renewsByInvoice);
    }
}
