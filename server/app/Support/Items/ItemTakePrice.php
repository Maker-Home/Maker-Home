<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\People\Person;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\PricedLine;

/**
 * What taking an item now would charge (docs/design.md SVC-2, SVC-3, PAY-18, PAY-33): the days of its
 * first part of a term, up to the day before the next billing day, or a whole term for a donation, priced;
 * for a price paid once, no days and its one line; who would pay; the day its terms are counted from;
 * how many units are free, for an item that hands out numbered units; and what it would be included with,
 * where the holder has room under an item's included units (SVC-11), when its days end with the included
 * term and nothing is charged.
 */
final readonly class ItemTakePrice
{
    /**
     * @param  ?LineTerm  $days  The days its first part of a term pays for; null for a price paid once.
     * @param  PricedLine  $line  What it costs, as the price quote priced it.
     * @param  Person  $payer  Who would pay.
     * @param  BillingDay  $billingDay  The day its terms are counted from.
     * @param  ?int  $freeUnits  How many units are free to the holder, as the waitlist answers it; null for an item with no numbered units.
     * @param  ?IncludedWith  $includedWith  What it would be included with; null where it would be charged as any take.
     */
    public function __construct(
        public ?LineTerm $days,
        public PricedLine $line,
        public Person $payer,
        public BillingDay $billingDay,
        public ?int $freeUnits,
        public ?IncludedWith $includedWith = null,
    ) {}

    /**
     * Whether a charge would be ordered: the line costs something, and the take is not included.
     */
    public function charges(): bool
    {
        return $this->includedWith === null && $this->line->total()->amount > 0;
    }
}
