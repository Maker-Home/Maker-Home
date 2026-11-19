<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Requests\Billing\ListUpcomingRenewalsRequest;
use App\Http\Resources\Billing\BillingUpcomingRenewalList;
use App\Services\Billing\BillingAccounts;
use App\Services\Lists\DayRanges;
use App\Support\Api\Caller;

/**
 * List the renewals expected between two days (docs/design.md PAY-33): for each payer and day, what falls
 * due then at its list price, as things stand now, the soonest first. Each thing says whether it renews
 * by invoice; a membership whose renewal is held is listed on its day with the reasons that hold it, and
 * left out of the total. A payer is named whole only to a caller who may be given that person; the
 * renewal of anyone else is listed with no payer (R129).
 */
final readonly class ListUpcomingRenewals
{
    /**
     * @param  BillingAccounts  $accounts  Reads the renewals.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(private BillingAccounts $accounts, private DayRanges $ranges) {}

    /**
     * List them.
     *
     * @param  ListUpcomingRenewalsRequest  $request  The two days.
     */
    public function __invoke(ListUpcomingRenewalsRequest $request): BillingUpcomingRenewalList
    {
        return new BillingUpcomingRenewalList($this->accounts->upcoming($request->from($this->ranges), $request->until($this->ranges), Caller::of($request)));
    }
}
