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
 * What refunds confirmed and not yet settled hold (docs/design.md PAY-5, PAY-10, PAY-41): of a line, of the
 * credit a payment left, and of a credit an order names, as a move down made now names the credit it left;
 * and whether the system's own refund of a payment's credit is under way or went back (PAY-24).
 * The ledger's writer asks it before it voids a line or releases a credit, its reader before it counts a
 * credit to spend, and {@see RefundOrders} before it orders or confirms one. It reads the orders alone, so the writer that asks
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
     * What refunds of one payment, confirmed and not yet settled, hold of a line.
     *
     * @param  Payment  $payment  The payment.
     * @param  InvoiceLine  $line  The line.
     */
    #[\Override]
    public function heldOfPaymentLine(Payment $payment, InvoiceLine $line): int
    {
        return (int) RefundOrderLine::query()->where('invoice_line_id', $line->id)
            ->whereIn('refund_order_id', RefundOrder::query()->select('id')->where('payment_id', $payment->id)->whereIn('state', self::underWay()))->sum('amount');
    }

    /**
     * What refunds confirmed and not yet settled hold of each of some lines, of any payment, in one
     * statement, as {@see heldOf()} answers for one.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, int> In minor units, by the line's row key; a line nothing holds is left out.
     */
    public function heldOfLines(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $held = [];
        foreach (RefundOrderLine::query()->whereIn('invoice_line_id', $lineKeys)->whereIn('refund_order_id', RefundOrder::query()->select('id')->whereIn('state', self::underWay()))
            ->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->get() as $row) {
            $held[(int) $row->getAttribute('invoice_line_id')] = (int) $row->getAttribute('amount');
        }

        return $held;
    }

    /**
     * What refunds confirmed and not yet settled hold of the credit a payment left: of its orders that name
     * no credit.
     *
     * @param  Payment  $payment  The payment.
     */
    #[\Override]
    public function creditHeldOf(Payment $payment): int
    {
        return (int) RefundOrder::query()->where('payment_id', $payment->id)->whereNull('credit_id')->whereIn('state', self::underWay())->sum('credit_amount');
    }

    /**
     * What refunds confirmed and not yet settled hold of each of some credits they name.
     *
     * @param  list<int>  $creditKeys  The credits' row keys.
     * @return array<int, int> In minor units, by the credit's row key; a credit nothing holds is left out.
     */
    #[\Override]
    public function creditsHeld(array $creditKeys): array
    {
        if ($creditKeys === []) {
            return [];
        }
        $held = [];
        foreach (RefundOrder::query()->whereIn('credit_id', $creditKeys)->whereIn('state', self::underWay())->selectRaw('credit_id, sum(credit_amount) as amount')->groupBy('credit_id')->get() as $row) {
            $held[(int) $row->getAttribute('credit_id')] = (int) $row->getAttribute('amount');
        }

        return $held;
    }

    /**
     * Whether a refund that nobody ordered, of the credit a payment left, is under way or succeeded: an order
     * of the payment that names no credit, takes some of its credit, and names no person and no key.
     *
     * @param  Payment  $payment  The payment.
     */
    #[\Override]
    public function creditRefundedBySystem(Payment $payment): bool
    {
        return RefundOrder::query()->where('payment_id', $payment->id)->whereNull('credit_id')->where('credit_amount', '>', 0)
            ->whereNull('ordered_by_person_id')->whereNull('ordered_by_integration_key_id')
            ->whereIn('state', [...self::underWay(), PaymentReportsRefundState::Succeeded->value])->exists();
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
