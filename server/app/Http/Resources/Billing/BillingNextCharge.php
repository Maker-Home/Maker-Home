<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;

/**
 * What falls due next on an account (PAY-32, PAY-33): the day, each line with its tax,
 * the tax by name, and the total, priced as it would be charged today. Credit is spent on it before the saved method is.
 */
#[Example(['dueOn' => '2030-06-15'])]
final readonly class BillingNextCharge
{
    /**
     * @param  string  $dueOn  The day it falls due, `Y-m-d`; today where it is due already.
     * @param  list<BillingChargeLine>  $lines  Its lines, in the order they would be invoiced.
     * @param  Money  $tax  The tax on all of them.
     * @param  list<BillingChargeTax>  $taxes  That tax by name: each tax of its lines once, its amounts on every line added up, in the order the lines first name them, which add up to the tax; empty where none applies.
     * @param  Money  $total  What it comes to, tax included.
     */
    public function __construct(
        public string $dueOn,
        public array $lines,
        public Money $tax,
        public array $taxes,
        public Money $total,
    ) {}
}
