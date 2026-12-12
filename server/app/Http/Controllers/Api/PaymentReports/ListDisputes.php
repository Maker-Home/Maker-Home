<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\ListDisputesRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the disputes payment companies reported (docs/design.md PAY-11, ADM-1): every one, or only those
 * opened and not decided, the newest first. A dispute is its payer's money and names them whole, so the
 * list is refused to a caller who may not see the money of everyone or does not hold the permission to view people, naming the permission
 * that would show the first it lacks (R129), and the refusal is counted as a security event once the
 * operation's transaction has ended (SEC-10, SEC-28): the one answer a dispute's place in the list asks too
 * ({@see PayerListVisibility}).
 */
final readonly class ListDisputes
{
    /**
     * @param  Disputes  $disputes  The disputes.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's disputes.
     */
    public function __construct(
        private Disputes $disputes,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * One page of the disputes.
     *
     * @param  ListDisputesRequest  $request  The filter and the page.
     * @return Page<PaymentReportsDispute>|Refusal A refusal with code `permissionMissing` for a caller who
     *                                             may not see the money of every payer or the permission to view people,
     *                                             `secondFactorNeeded` where only their roles would let them
     *                                             and those powers are not live, or `invalidArgument` for a cursor
     *                                             this list did not give.
     */
    public function __invoke(ListDisputesRequest $request): Page|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $page = $this->disputes->page($request->openOnly(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(PaymentReportsDispute::of(...), $this->disputes->views($page->items)));
    }
}
