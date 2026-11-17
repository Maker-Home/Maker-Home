<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Http\Requests\PaymentReports\ListRefundOrdersRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\PayerSight;
use App\Services\PaymentReports\RefundOrderList;
use App\Services\PaymentReports\RefundOrders;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the orders to give money back (docs/design.md PAY-10, PAY-16, ADM-1): every one, or only those that
 * stand in some states, or only those stuck at their payment company, the newest first, each as its read
 * gives it. The admin's page of stuck refunds calls it when it opens, to settle each by hand. An order is
 * its payer's money and names them whole, so the list is refused to a caller who may not see the money and
 * the name of everyone, naming the permission that would show the first it lacks (R129), and the refusal
 * is counted as a security event once the operation's transaction has ended (SEC-10, SEC-28).
 */
final readonly class ListRefundOrders
{
    /**
     * @param  RefundOrderList  $list  The orders.
     * @param  RefundOrders  $orders  An order as read.
     * @param  PayerSight  $sight  Whether the caller may see every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private RefundOrderList $list,
        private RefundOrders $orders,
        private PayerSight $sight,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the orders.
     *
     * @param  ListRefundOrdersRequest  $request  The filters and the page.
     * @return Page<PaymentReportsRefundOrder>|Refusal A refusal with code `permissionMissing` for a caller
     *                                                 who may not see the money and the name of every
     *                                                 payer, `secondFactorNeeded` where only their roles
     *                                                 would let them and those powers are not live, or
     *                                                 `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListRefundOrdersRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->sight->forEveryone($caller);
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        $page = $this->list->page($request->states(), $request->stuck(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (RefundOrder $order): PaymentReportsRefundOrder => PaymentReportsRefundOrder::of($this->orders->view($order)), $page->items), $page->nextCursor);
    }
}
