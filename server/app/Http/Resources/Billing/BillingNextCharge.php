<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Http\Resources\Memberships\Money;

/**
 * What falls due next on an account (docs/design.md PAY-32, PAY-33): the day, each line with its tax,
 * and the total, priced as it would be charged today. Credit is spent on it before the saved method is.
 */
final readonly class BillingNextCharge
{
    /**
     * @param  string  $dueOn  The day it falls due, `Y-m-d`; today where it is due already.
     * @param  list<BillingChargeLine>  $lines  Its lines, in the order they would be invoiced.
     * @param  Money  $tax  The tax on all of them.
     * @param  Money  $total  What it comes to, tax included.
     */
    public function __construct(
        public string $dueOn,
        public array $lines,
        public Money $tax,
        public Money $total,
    ) {}
}
