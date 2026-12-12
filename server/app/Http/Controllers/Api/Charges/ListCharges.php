<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Charges;

use App\Http\Requests\Charges\ListChargesRequest;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Payments\ChargeList;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the charges (docs/design.md PAY-16, ADM-1): every one, or only those that stand in some states, or
 * only those stuck at their payment company, the newest first, each as its read gives it. The admin's
 * page of stuck charges calls it when it opens, to settle each by hand. A charge is its payer's money and
 * names them whole, so the list is refused to a caller who may not see the money and the name of
 * everyone, naming the permission that would show the first it lacks (R129), and the refusal is counted
 * as a security event once the operation's transaction has ended (SEC-10, SEC-28): the one answer
 * {@see PayerListVisibility} gives it and a record's place in it alike.
 */
final readonly class ListCharges
{
    /**
     * @param  ChargeList  $charges  The charges.
     * @param  PaymentsReader  $reader  A charge as read.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's charges.
     */
    public function __construct(
        private ChargeList $charges,
        private PaymentsReader $reader,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * One page of the charges.
     *
     * @param  ListChargesRequest  $request  The filters and the page.
     * @return Page<PaymentsCharge>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                      see the money and the name of every payer,
     *                                      `secondFactorNeeded` where only their roles would let them and
     *                                      those powers are not live, or `invalidArgument` for a cursor this list
     *                                      did not give.
     */
    public function __invoke(ListChargesRequest $request): Page|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $page = $this->charges->page($request->states(), $request->stuck(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(PaymentsCharge::of(...), $this->reader->chargeViews($page->items)));
    }
}
