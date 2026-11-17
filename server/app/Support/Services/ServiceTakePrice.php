<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Models\People\Person;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\PricedLine;

/**
 * What taking an extra service now would charge (docs/design.md SVC-2, SVC-3, PAY-33): the days of its
 * first part of a term, up to the day before the next billing day, priced; who would pay; the billing day
 * its terms are counted from; and how many units are free, for a service that hands out numbered units.
 */
final readonly class ServiceTakePrice
{
    /**
     * @param  LineTerm  $days  The days its first part of a term pays for.
     * @param  PricedLine  $line  Those days as the price quote priced them.
     * @param  Person  $payer  Who would pay.
     * @param  BillingDay  $billingDay  The billing day its terms are counted from.
     * @param  ?int  $freeUnits  How many units are free to the holder, as the waitlist answers it; null for a service with no numbered units.
     */
    public function __construct(
        public LineTerm $days,
        public PricedLine $line,
        public Person $payer,
        public BillingDay $billingDay,
        public ?int $freeUnits,
    ) {}

    /**
     * Whether a charge would be ordered: the line costs something.
     */
    public function charges(): bool
    {
        return $this->line->total()->amount > 0;
    }
}
