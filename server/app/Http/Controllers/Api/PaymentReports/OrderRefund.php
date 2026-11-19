<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\PaymentReports\OrderRefundRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\Ledger\Payment;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Order a refund of a payment (docs/design.md PAY-10, PAY-50): what goes back in all, why, and what goes
 * back of each line where the admin chooses. Nothing moves: the money goes back through the payment company
 * that took the payment once the order is confirmed, by a second call that asks for a reauthentication naming the
 * amount and the person (SEC-59). An order nobody confirms lapses after the setting
 * `paymentReportsRefundOrderDays`. A payment that the import brought is given back through its payment
 * company's plugin where it carries the company's id for its charge (D217). The admin answers whether the
 * member's paid-through day moves back, no where it is left out (D223): a yes is taken only for the whole
 * of a term's dues. Ending the membership too is a second act. A refund names the admin who ordered it, so `money.payment.refund` is for a person only
 * (PRM-14). It is refused without an `Idempotency-Key`, so a second press orders no second refund (API-4).
 */
final readonly class OrderRefund
{
    /**
     * @param  RefundOrders  $orders  Writes the order and reads it back.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RefundOrders $orders,
        private PersonRecords $people,
    ) {}

    /**
     * Order it.
     *
     * @param  OrderRefundRequest  $request  The amount, the reason and the lines.
     * @param  Payment  $paymentId  The payment the path named.
     * @return PaymentReportsRefundOrder|Refusal A refusal with code `notRefundableHere` for a payment not
     *                                           taken through this system, `pluginNotOffered` where the one
     *                                           that took it cannot be asked now, `currencyRefused` for
     *                                           another currency, `unknownReference` for a line the payment
     *                                           did not pay, `refundTooLarge` for more than is left of it, or
     *                                           `partRefundNotOffered` where its company gives back only the whole,
     *                                           or `paidThroughStays` for a yes to moving the paid-through
     *                                           day back on anything but the whole of a term's dues.
     *
     * @throws \LogicException When the caller names no person on file, which a permission for a person only
     *                         never lets through.
     */
    public function __invoke(OrderRefundRequest $request, Payment $paymentId): PaymentReportsRefundOrder|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('money.payment.refund is for a person only, and the caller is a person on file.');
        }
        $order = $this->orders->order($paymentId, $request->amount(), $request->lines(), $request->reason(), ActedBy::person($by), $request->movesPaidThroughBack());

        return $order instanceof Refusal ? $order : PaymentReportsRefundOrder::of($this->orders->view($order));
    }
}
