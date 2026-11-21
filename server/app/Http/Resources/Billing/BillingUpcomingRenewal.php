<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;

/**
 * One payer's renewal expected on a day (docs/design.md PAY-33): what falls due, at its list price before
 * any discount or tax, as things stand now. A membership whose renewal is held is listed on its day with
 * its reasons, and is left out of the total.
 */
final readonly class BillingUpcomingRenewal
{
    /**
     * @param  string  $dueOn  The day it falls due, `Y-m-d`.
     * @param  ?PersonSummary  $payer  Who pays, named whole; null where the caller may not be given that person.
     * @param  list<BillingDueThing>  $things  What falls due, in the order it would be invoiced.
     * @param  Money  $listTotal  What it comes to at list price, before any discount or tax: a held renewal is left out, since it will not be invoiced on the day while it is held.
     */
    public function __construct(
        public string $dueOn,
        #[Derived] public ?PersonSummary $payer,
        public array $things,
        #[Derived] public Money $listTotal,
    ) {}
}
