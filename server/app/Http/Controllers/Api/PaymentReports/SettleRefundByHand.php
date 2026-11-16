<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\SettleRefundByHandRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Support\Refusal;

/**
 * Settle by hand a refund that could not be settled (docs/design.md PAY-10, PAY-16): an admin who has
 * looked at the payment company's own records states what they show. Given back, with the company's id for
 * the refund and the day, records the refund on the ledger exactly as the worker would have; not given back
 * records it as failed, which frees what it held of the payment. Only a refund sent or pending for longer
 * than the setting `paymentsChargeStuckAfterSeconds` is settled this way, which the settling job reports
 * at error on each run until it is; the change is audited under the admin. It is for a person only, asks for
 * a reauthentication each time, and is refused without an `Idempotency-Key`.
 */
final readonly class SettleRefundByHand
{
    /**
     * @param  RefundWorker  $worker  Settles it, under the refund's lock.
     * @param  RefundOrders  $orders  Reads it back for the answer.
     */
    public function __construct(private RefundWorker $worker, private RefundOrders $orders) {}

    /**
     * Settle it.
     *
     * @param  SettleRefundByHandRequest  $request  What the company's records show.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     * @return PaymentReportsRefundOrder|Refusal The order as it now stands. A refusal with code
     *                                           `refundNotStuck` for one not sent or pending past the
     *                                           setting's age, or that the worker is working now.
     */
    public function __invoke(SettleRefundByHandRequest $request, RefundOrder $refundOrderId): PaymentReportsRefundOrder|Refusal
    {
        $settled = $this->worker->settleByHand($refundOrderId, $request->companyReference(), $request->givenBackOn());

        return $settled instanceof Refusal ? $settled : PaymentReportsRefundOrder::of($this->orders->view($settled));
    }
}
