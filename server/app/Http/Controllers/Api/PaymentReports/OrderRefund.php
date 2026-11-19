<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\OrderRefundRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\Ledger\Payment;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Order a refund of a payment (docs/design.md PAY-10, PAY-50): what goes back in all, why, and what goes
 * back of each line where the admin chooses. Nothing moves: the money goes back through the payment company
 * that took the payment once the order is confirmed, by a second call that asks for a reauthentication naming the
 * amount and the person (SEC-59). An order nobody confirms lapses after the setting
 * `paymentReportsRefundOrderDays`. A payment that the import brought is given back through its payment
 * company's plugin where it carries the company's id for its charge (D217). The admin answers whether the
 * member's paid-through day moves back, no where it is left out (D223): a yes is taken only for the whole
 * of a term's dues. Ending the membership too is a second act. A refund names the admin who ordered it, or
 * the integration key given the permission that ordered it (API-22); until the migration that keeps the key
 * has run, a key is refused as unavailable. It is refused without an `Idempotency-Key`, so a second press
 * orders no second refund (API-4).
 */
final readonly class OrderRefund
{
    /**
     * @param  RefundOrders  $orders  Writes the order and reads it back.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an order keeps the key yet.
     */
    public function __construct(
        private RefundOrders $orders,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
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
     *                                           day back on anything but the whole of a term's dues;
     *                                           `noCredential` for a caller who is neither a person on file
     *                                           nor a key; `unavailable` for a key while the update that
     *                                           keeps it has not run.
     */
    public function __invoke(OrderRefundRequest $request, Payment $paymentId): PaymentReportsRefundOrder|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'order refunds', ['refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $order = $this->orders->order($paymentId, $request->amount(), $request->lines(), $request->reason(), $by, $request->movesPaidThroughBack());

        return $order instanceof Refusal ? $order : PaymentReportsRefundOrder::of($this->orders->view($order));
    }
}
