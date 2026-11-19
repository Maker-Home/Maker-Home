<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm an order to give money back (docs/design.md PAY-10, SEC-59): the refund is sent to the payment
 * company that took the payment, by a worker, and the order is answered with its refund under way; it is
 * read until it settles. It asks for a standing reauthentication, whose page names the amount and the person,
 * read from the order as stored. An order confirmed before is answered as it stands and gives nothing back
 * again. It is refused without an `Idempotency-Key` (API-4).
 */
final readonly class ConfirmRefundOrder
{
    /**
     * @param  RefundOrders  $orders  Confirms the order and reads it back.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RefundOrders $orders,
        private PersonRecords $people,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which names the admin.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     * @return PaymentReportsRefundOrder|Refusal A refusal with code `refundOrderLapsed` for an order that has
     *                                           lapsed, or `refundTooLarge` where what it gives back is no
     *                                           longer left of its payment.
     *
     * @throws \LogicException When the caller names no person on file, which a permission for a person only
     *                         never lets through.
     */
    public function __invoke(Request $request, RefundOrder $refundOrderId): PaymentReportsRefundOrder|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('money.payment.refund is for a person only, and the caller is a person on file.');
        }
        $order = $this->orders->confirm($refundOrderId, ActedBy::person($by));

        return $order instanceof Refusal ? $order : PaymentReportsRefundOrder::of($this->orders->view($order));
    }
}
