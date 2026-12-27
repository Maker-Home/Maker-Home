<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Http\Requests\Refunds\ListRefundOrdersRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\RefundOrderList;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the orders to give money back (PAY-10, PAY-16, ADM-1): every one, or only those that
 * stand in some states, only those stuck at their payment company, or only those of one payment, the newest first, each as its read
 * gives it. An order is its payer's money and names them whole, so the list is refused to a caller who may
 * not see the money of everyone or does not hold the permission to view people, naming the permission that
 * would show the first it lacks, and the refusal is counted as a security event once the operation's
 * transaction has ended (SEC-10, SEC-28), in the one answer given for the list and for a record's place in
 * it alike. A payment's read gives the first page of its orders not settled as an include, and the payment's page
 * goes on from its cursor.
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
        $page = $this->list->page($request->states(), $request->stuck(), $request->page(), $request->paymentId());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(PaymentReportsRefundOrder::of(...), $this->orders->views($page->items)));
    }
}
