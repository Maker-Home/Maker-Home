<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\PaymentReports\RefundOrders;

/**
 * Read one order to give money back (docs/design.md PAY-10): its amount and lines, its payer, and where it
 * stands, from waiting for its confirmation, or lapsed, to given back or failed at the payment company. It
 * is how a refund under way is followed until it settles. It names its payer whole and is their money, so a
 * payer the caller may not be given is answered as an id that names nothing (R129), and its admins are named
 * only to a caller who sees the admin class of that payer.
 */
final readonly class ReadRefundOrder
{
    /**
     * @param  RefundOrders  $orders  The order as read.
     */
    public function __construct(private RefundOrders $orders) {}

    /**
     * The order.
     *
     * @param  RefundOrder  $refundOrderId  The order the path named.
     */
    public function __invoke(RefundOrder $refundOrderId): PaymentReportsRefundOrder
    {
        return PaymentReportsRefundOrder::of($this->orders->view($refundOrderId));
    }
}
