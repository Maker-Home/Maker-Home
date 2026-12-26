<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;

/**
 * One tax on the next charge or on one of its lines (PAY-32, PAY-68): its name, as an
 * invoice's line names its taxes, and its amount, from the same figures the charge's tax is worked out from.
 */
#[Example(['name' => 'Sales tax'])]
final readonly class BillingChargeTax
{
    /**
     * @param  string  $name  The tax's name, as the tax table holds it.
     * @param  Money  $amount  What it adds: on a line, the line's own; on the charge, the same tax of every line added up.
     */
    public function __construct(
        public string $name,
        public Money $amount,
    ) {}
}
