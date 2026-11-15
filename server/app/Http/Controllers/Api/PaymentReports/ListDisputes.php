<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Http\Requests\PaymentReports\ListDisputesRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Models\PaymentReports\Dispute;
use App\Services\Ledger\PayerSight;
use App\Services\PaymentReports\Disputes;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the disputes payment companies reported (docs/design.md PAY-11, ADM-1): every one, or only those
 * opened and not decided, the newest first. A dispute is its payer's money and names them whole, so the
 * list is refused to a caller who may not see the money and the name of everyone, naming the permission
 * that would show the first it lacks (R129), and the refusal is counted as a security event once the
 * operation's transaction has ended (SEC-10, SEC-28).
 */
final readonly class ListDisputes
{
    /**
     * @param  Disputes  $disputes  The disputes.
     * @param  PayerSight  $sight  Whether the caller may see every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private Disputes $disputes,
        private PayerSight $sight,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the disputes.
     *
     * @param  ListDisputesRequest  $request  The filter and the page.
     * @return Page<PaymentReportsDispute>|Refusal A refusal with code `permissionMissing` for a caller who
     *                                             may not see the money and the name of every payer,
     *                                             `secondFactorNeeded` where only their roles would let them
     *                                             and those powers are not live, or `malformed` for a cursor
     *                                             this list did not give.
     */
    public function __invoke(ListDisputesRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->sight->forEveryone($caller);
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        $page = $this->disputes->page($request->openOnly(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Dispute $dispute): PaymentReportsDispute => PaymentReportsDispute::of($this->disputes->view($dispute)), $page->items), $page->nextCursor);
    }
}
