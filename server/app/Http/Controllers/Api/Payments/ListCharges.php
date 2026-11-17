<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Http\Requests\Payments\ListChargesRequest;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Payments\Charge;
use App\Services\Ledger\PayerSight;
use App\Services\Payments\ChargeList;
use App\Services\Payments\PaymentsReader;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the charges (docs/design.md PAY-16, ADM-1): every one, or only those that stand in some states, or
 * only those stuck at their payment company, the newest first, each as its read gives it. The admin's
 * page of stuck charges calls it when it opens, to settle each by hand. A charge is its payer's money and
 * names them whole, so the list is refused to a caller who may not see the money and the name of
 * everyone, naming the permission that would show the first it lacks (R129), and the refusal is counted
 * as a security event once the operation's transaction has ended (SEC-10, SEC-28).
 */
final readonly class ListCharges
{
    /**
     * @param  ChargeList  $charges  The charges.
     * @param  PaymentsReader  $reader  A charge as read.
     * @param  PayerSight  $sight  Whether the caller may see every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private ChargeList $charges,
        private PaymentsReader $reader,
        private PayerSight $sight,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the charges.
     *
     * @param  ListChargesRequest  $request  The filters and the page.
     * @return Page<PaymentsCharge>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                      see the money and the name of every payer,
     *                                      `secondFactorNeeded` where only their roles would let them and
     *                                      those powers are not live, or `malformed` for a cursor this list
     *                                      did not give.
     */
    public function __invoke(ListChargesRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->sight->forEveryone($caller);
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        $page = $this->charges->page($request->states(), $request->stuck(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Charge $charge): PaymentsCharge => PaymentsCharge::of($this->reader->chargeView($charge)), $page->items), $page->nextCursor);
    }
}
