<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Http\Requests\Refunds\ListRefundOrdersRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\RefundOrderList;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the orders to give money back (docs/design.md PAY-10, PAY-16, ADM-1): every one, or only those that
 * stand in some states, or only those stuck at their payment company, the newest first, each as its read
 * gives it. The admin's page of stuck refunds calls it when it opens, to settle each by hand. An order is
 * its payer's money and names them whole, so the list is refused to a caller who may not see the money of
 * everyone or does not hold the permission to view people, naming the permission that would show the first it lacks (R129), and the refusal
 * is counted as a security event once the operation's transaction has ended (SEC-10, SEC-28): the one answer
 * {@see PayerListVisibility} gives it and a record's place in it alike.
 */
final readonly class ListRefundOrders
{
    /**
     * @param  RefundOrderList  $list  The orders.
     * @param  RefundOrders  $orders  An order as read.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's orders.
     */
    public function __construct(
        private RefundOrderList $list,
        private RefundOrders $orders,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * One page of the orders.
     *
     * @param  ListRefundOrdersRequest  $request  The filters and the page.
     * @return Page<PaymentReportsRefundOrder>|Refusal A refusal with code `permissionMissing` for a caller
     *                                                 who may not see the money of every
     *                                                 payer or the permission to view people, `secondFactorNeeded` where only their roles
     *                                                 would let them and those powers are not live, or
     *                                                 `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListRefundOrdersRequest $request): Page|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $page = $this->list->page($request->states(), $request->stuck(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(fn (RefundOrder $order): PaymentReportsRefundOrder => PaymentReportsRefundOrder::of($this->orders->view($order)), $page->items));
    }
}
