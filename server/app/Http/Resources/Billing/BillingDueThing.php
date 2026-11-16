<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Memberships\Money;
use App\Support\Ledger\DueItem;

/**
 * One thing that falls due (docs/design.md PAY-33): what it is for, its words, its list price and the days
 * it pays for.
 */
final readonly class BillingDueThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The public id of what it is for.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $listPrice  Its list price, before any discount or tax.
     * @param  ?string  $termStartsOn  The first day it pays for, `Y-m-d`; null for none.
     * @param  ?string  $termEndsOn  The last day it pays for, `Y-m-d`; null for none.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $listPrice,
        public ?string $termStartsOn,
        public ?string $termEndsOn,
    ) {}

    /**
     * The answer for a thing that falls due.
     *
     * @param  DueItem  $item  The thing.
     */
    public static function of(DueItem $item): self
    {
        return new self($item->type, $item->forId, $item->words, Money::of($item->amount), $item->term?->startsOn, $item->term?->endsOn);
    }
}
