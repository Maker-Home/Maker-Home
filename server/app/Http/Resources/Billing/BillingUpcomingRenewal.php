<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * One payer's renewal expected on a day (docs/design.md PAY-33): what falls due, at its list price before
 * any discount or tax, as things stand now.
 */
final readonly class BillingUpcomingRenewal
{
    /**
     * @param  string  $dueOn  The day it falls due, `Y-m-d`.
     * @param  ?PublicId  $payerPersonId  Who pays; null where the caller may not be given that person.
     * @param  list<BillingDueThing>  $things  What falls due, in the order it would be invoiced.
     * @param  Money  $listTotal  What it comes to at list price, before any discount or tax.
     */
    public function __construct(
        public string $dueOn,
        public ?PublicId $payerPersonId,
        public array $things,
        public Money $listTotal,
    ) {}
}
