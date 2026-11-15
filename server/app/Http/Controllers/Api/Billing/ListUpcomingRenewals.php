<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Requests\Billing\ListUpcomingRenewalsRequest;
use App\Http\Resources\Billing\BillingUpcomingRenewalList;
use App\Services\Billing\BillingAccounts;
use App\Support\Api\Caller;

/**
 * List the renewals expected between two days (docs/design.md PAY-33): for each payer and day, what falls
 * due then at its list price, as things stand now, the soonest first. A payer is named only to a caller
 * who may be given that person; the renewal of anyone else is listed with no payer.
 */
final readonly class ListUpcomingRenewals
{
    /**
     * @param  BillingAccounts  $accounts  Reads the renewals.
     */
    public function __construct(private BillingAccounts $accounts) {}

    /**
     * List them.
     *
     * @param  ListUpcomingRenewalsRequest  $request  The two days.
     */
    public function __invoke(ListUpcomingRenewalsRequest $request): BillingUpcomingRenewalList
    {
        return new BillingUpcomingRenewalList($this->accounts->upcoming($request->from(), $request->to(), Caller::of($request)));
    }
}
