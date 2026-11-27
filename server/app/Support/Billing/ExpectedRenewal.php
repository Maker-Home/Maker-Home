<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Http\Resources\Billing\BillingDueThing;
use App\Support\Memberships\Money;

/**
 * One payer's renewal expected on a day, as the billing schedule reads it (docs/design.md PAY-33): the
 * payer's public id, the day, what falls due and what is held, and the list total, which leaves a held
 * renewal out. It names nobody: whoever reads it decides whom a reader may be given.
 */
final readonly class ExpectedRenewal
{
    /**
     * @param  string  $payerId  The payer's public id.
     * @param  string  $dueOn  The day it falls due, `Y-m-d`.
     * @param  list<BillingDueThing>  $things  What falls due, then what is held, in the order it would be invoiced.
     * @param  Money  $listTotal  What falls due at list price in the organization's currency, before any discount or tax, a held
     *                            renewal and an item in another currency left out.
     */
    public function __construct(
        public string $payerId,
        public string $dueOn,
        public array $things,
        public Money $listTotal,
    ) {}
}
