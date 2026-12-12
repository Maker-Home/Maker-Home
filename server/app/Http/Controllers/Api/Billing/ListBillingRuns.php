<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Requests\Billing\ListBillingRunsRequest;
use App\Http\Resources\Billing\BillingRunEntry;
use App\Services\Billing\BillingAccounts;
use App\Services\Lists\DayRanges;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what the billing runs of some days did (docs/design.md PAY-33): for each day and payer, whether
 * what fell due was charged, invoiced, left out or not invoiced, and why, with the invoice and the charge
 * and where that charge stands now, a failed one among them. A payer is named whole only to a caller who
 * may be given that person; anyone else's row is listed with no payer (R129).
 */
final readonly class ListBillingRuns
{
    /**
     * @param  BillingAccounts  $accounts  Reads the runs.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(private BillingAccounts $accounts, private DayRanges $ranges) {}

    /**
     * One page of them.
     *
     * @param  ListBillingRunsRequest  $request  The two days and the page.
     * @return Page<BillingRunEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListBillingRunsRequest $request): Page|Refusal
    {
        return $this->accounts->runs($request->from($this->ranges), $request->until($this->ranges), $request->page(), Caller::of($request));
    }
}
