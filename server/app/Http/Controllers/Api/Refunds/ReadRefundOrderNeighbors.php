<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Http\Requests\Refunds\ReadRefundOrderNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Http\Resources\Reference;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\RefundOrderList;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Read where an order to give money back stands in the list of orders (docs/design.md ADM-1, PAY-10, PAY-16):
 * the orders before and after it under the list's own filters, the newest first, its place and the total, so
 * that an order's page can step through the list it was opened from, the stuck refunds among them. Each
 * neighbor is named by what the list's row shows of it: its payer's name and its amount, as `<their name>, $25.00`.
 * The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call ({@see RefundOrderList::neighbors()}): under the
 * list's permission, and only to a caller the list is given, who sees the money and the name of every payer
 * ({@see PayerListVisibility}); any other is refused in the list's words and counted as the list counts it. An
 * order whose payer the caller may not be given is refused before anything of the list is read, as reading
 * the order refuses it and as an id that names nothing is (R129). An order the filters do not keep now holds
 * its place.
 */
final readonly class ReadRefundOrderNeighbors
{
    /**
     * @param  RefundOrderList  $list  The list.
     * @param  RefundOrders  $orders  An order as the list's row reads it.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's orders.
     */
    public function __construct(
        private RefundOrderList $list,
        private RefundOrders $orders,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * The order's place.
     *
     * @param  ReadRefundOrderNeighborsRequest  $request  The list's filters.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see the
     *                               money and the name of every payer, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadRefundOrderNeighborsRequest $request, RefundOrder $refundOrderId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $neighbors = $this->list->neighbors($request->states(), $request->stuck(), $refundOrderId);

        return ListNeighbors::of($neighbors->map(fn (RefundOrder $order): ListNeighbor => new ListNeighbor($order->publicId(), $this->name($order))));
    }

    /**
     * What the list's row shows of an order, in a few words: its payer's name and its amount.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function name(RefundOrder $order): string
    {
        $view = $this->orders->view($order);

        return Reference::of($view->payer)->name.', '.LedgerAmounts::words(new Money($order->amount, $order->currency));
    }
}
