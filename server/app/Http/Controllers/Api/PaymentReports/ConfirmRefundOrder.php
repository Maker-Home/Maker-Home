<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\PaymentReports\RefundOrder;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm an order to give money back (docs/design.md PAY-10, SEC-59): the refund is sent to the payment
 * company that took the payment, by a worker, and the order is answered with its refund under way; it is
 * read until it settles. It asks for a standing reauthentication, whose page names the amount and the person,
 * read from the order as stored. An order confirmed before is answered as it stands and gives nothing back
 * again. An integration key given the permission confirms it too, and the order names the key as who
 * confirmed it (API-22); until the migration that keeps the key has run, a key is refused as unavailable.
 * It is refused without an `Idempotency-Key` (API-4).
 */
final readonly class ConfirmRefundOrder
{
    /**
     * @param  RefundOrders  $orders  Confirms the order and reads it back.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an order keeps the key yet.
     */
    public function __construct(
        private RefundOrders $orders,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which names the admin or the key.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     * @return PaymentReportsRefundOrder|Refusal A refusal with code `refundOrderLapsed` for an order that has
     *                                           lapsed, or `refundTooLarge` where what it gives back is no
     *                                           longer left of its payment; `pluginNotOffered` where
     *                                           the plugin that took it is switched off; `noCredential`
     *                                           for a caller who is neither a person on file nor a key;
     *                                           `unavailable` for a key while the update that keeps it has
     *                                           not run.
     */
    public function __invoke(Request $request, RefundOrder $refundOrderId): PaymentReportsRefundOrder|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'confirm refunds', ['refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $order = $this->orders->confirm($refundOrderId, $by);

        return $order instanceof Refusal ? $order : PaymentReportsRefundOrder::of($this->orders->view($order));
    }
}
