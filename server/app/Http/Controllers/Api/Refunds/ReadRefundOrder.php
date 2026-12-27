<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Http\Requests\Refunds\ReadRefundOrderRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Includes\IncludeReader;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;

/**
 * Read one order to give money back (PAY-10): its amount, its payer, and where it stands, from waiting for its
 * confirmation, or lapsed, to given back or failed at the payment company. It is how a refund under way is followed
 * until it settles. It names its payer whole and is their money, so a payer the caller may not be given is refused,
 * as an id that names nothing is (SEC-10), and its admins are named only to a caller who sees the admin class of
 * that payer.
 *
 * A caller names in `include` what to give beside it (API-25): its lines, the first page of listRefundOrderLines.
 * The answer then carries `included`, `includable` and `includeWaiting`; without `include` the order alone is
 * answered.
 */
final readonly class ReadRefundOrder
{
    /**
     * @param  RefundOrders  $orders  The order as read.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private RefundOrders $orders,
        private IncludeReader $includes,
    ) {}

    /**
     * The order.
     *
     * @param  ReadRefundOrderRequest  $request  The includes named, and the caller.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     */
    public function __invoke(ReadRefundOrderRequest $request, RefundOrder $refundOrderId): PaymentReportsRefundOrder
    {
        $answer = PaymentReportsRefundOrder::of($this->orders->view($refundOrderId));

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $refundOrderId, $refundOrderId->publicId(), $request->includes())) : $answer;
    }
}
