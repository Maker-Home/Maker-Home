<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

/**
 * The renewals expected between two days (docs/design.md PAY-33), the soonest first.
 */
final readonly class BillingUpcomingRenewalList
{
    /**
     * @param  list<BillingUpcomingRenewal>  $items  The renewals.
     */
    public function __construct(public array $items) {}
}
