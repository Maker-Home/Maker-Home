<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Ledger\RefundsUnderWay;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;

/**
 * What refunds confirmed and not yet settled hold (docs/design.md PAY-5, PAY-10, PAY-41): of a line, and of
 * the credit a payment left. The ledger's writer asks it before it voids a line or releases a credit, and
 * {@see RefundOrders} before it orders or confirms one. It reads the orders alone, so the writer that asks
 * it needs nothing else of refunds. Read under the payer's ledger lock to be relied on.
 */
final readonly class RefundHolds implements RefundsUnderWay
{
    /**
     * What refunds confirmed and not yet settled hold of a line, of any payment.
     *
     * @param  InvoiceLine  $line  The line.
     */
    #[\Override]
    public function heldOf(InvoiceLine $line): int
    {
        return (int) RefundOrderLine::query()->where('invoice_line_id', $line->id)
            ->whereIn('refund_order_id', RefundOrder::query()->select('id')->whereIn('state', self::underWay()))->sum('amount');
    }

    /**
     * What refunds confirmed and not yet settled hold of the credit a payment left.
     *
     * @param  Payment  $payment  The payment.
     */
    #[\Override]
    public function creditHeldOf(Payment $payment): int
    {
        return (int) RefundOrder::query()->where('payment_id', $payment->id)->whereIn('state', self::underWay())->sum('credit_amount');
    }

    /**
     * The states of an order on its way: confirmed and not yet settled.
     *
     * @return list<string>
     */
    public static function underWay(): array
    {
        return array_map(static fn (PaymentReportsRefundState $state): string => $state->value, array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => $state->isUnderWay())));
    }
}
