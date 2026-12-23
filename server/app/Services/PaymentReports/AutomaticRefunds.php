<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Jobs\Ledger\SendLedgerNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Services\Ledger\LedgerNotices;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\AutomaticRefundRefused;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Log\LoggerInterface;

/**
 * The one place a refund is ordered at once, with nobody asked (PAY-24): what a payment taken
 * through a plugin could not apply waits as a credit awaiting a decision, and is given back at once to the
 * method that paid, of that credit alone and of no line, by the system. The order and its confirmation are
 * {@see RefundOrders}'s, made in a savepoint, and carried out by {@see RefundWorker} as any refund is. Where
 * no refund can be made (a payment recorded by hand, an import with no company id, a plugin that cannot be
 * asked, a dispute, a company that refunds only the whole), nothing is ordered, it is logged at warning, and
 * the credit waits in the treasurer's list. While the order is under way it holds the credit, so a
 * second call finds nothing left, a release is refused and another order is too large. Where it fails, the
 * credit awaits again and the payer is told so by `payment.unapplied`, which then reads that it is held.
 *
 * Whether an order is one made at once is worked out, never stored: ordered by nobody,
 * naming no credit, its whole amount of the payment's credit awaiting a decision, and no lines.
 */
final readonly class AutomaticRefunds
{
    /** Why the money goes back, where the credit keeps no reason. */
    private const string REASON = 'The payment could not be applied, so it is refunded.';

    /**
     * @param  ConnectionResolverInterface  $connections  The savepoint the order and its confirmation are made in. Its default connection is asked at each call.
     * @param  RefundOrders  $orders  Orders and confirms the refund, and reads what of the credit is left.
     * @param  RefundOrderedByColumn  $orderedByColumn  Whether an order may name nobody as its orderer.
     * @param  Dispatcher  $jobs  Pushes the message to the payer again where the refund failed.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RefundOrders $orders,
        private RefundOrderedByColumn $orderedByColumn,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Order at once, and confirm, a refund of what a payment left as credit awaiting a decision and that no
     * refund under way holds, to the method that paid, by the system and with the credit's reason. Called in
     * the transaction that recorded the payment, after it, so the refund's job is pushed once the payment is
     * committed. A refusal of the order or its confirmation rolls back the savepoint, orders nothing, and is
     * logged at warning: the credit awaits the treasurer.
     *
     * @param  Payment  $payment  The payment, as recorded.
     * @return ?RefundOrder The order confirmed; null where nothing awaits or no refund can be made.
     */
    public function ofUnapplied(Payment $payment): ?RefundOrder
    {
        $left = $this->orders->creditLeftOf($payment);
        if ($left <= 0) {
            return null;
        }
        if (! $this->orderedByColumn->allowsNull()) {
            // An order the system makes names nobody, which the column must allow; where it does not, the credit
            // waits for the treasurer (OPS-11).
            $this->log->warning('A payment could not be applied and is not refunded at once before the database is upgraded; it waits for the treasurer', ['paymentId' => $payment->public_id]);

            return null;
        }
        try {
            return $this->connections->connection()->transaction(function () use ($payment, $left): RefundOrder {
                $order = $this->orders->order($payment, new Money($left, $payment->currency), null, $this->reasonOf($payment), ActedBy::system(), ofAwaitingCredit: true);
                if ($order instanceof Refusal) {
                    throw new AutomaticRefundRefused($order);
                }
                $confirmed = $this->orders->confirm($order, ActedBy::system());
                if ($confirmed instanceof Refusal) {
                    throw new AutomaticRefundRefused($confirmed);
                }

                return $confirmed;
            });
        } catch (AutomaticRefundRefused $refused) {
            $this->log->warning('A payment could not be applied and cannot be refunded at once; it waits for the treasurer', ['paymentId' => $payment->public_id, 'code' => $refused->refusal->code->value]);

            return null;
        }
    }

    /**
     * An order made at once that failed (PAY-24): where the payment's credit awaits a decision again, the
     * payer is sent `payment.unapplied` again, which reads that it is held; where nothing awaits (a refund
     * was recorded meanwhile, or the charge was settled by hand as not taken), nothing. Called in the
     * transaction that records the failure, under the payer's lock.
     *
     * @param  RefundOrder  $order  The order, failed.
     */
    public function failed(RefundOrder $order): void
    {
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();
        if ($this->orders->creditLeftOf($payment) <= 0) {
            return;
        }
        $this->jobs->dispatch(new SendLedgerNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id));
        $this->log->info('A refund made at once failed; the payment waits for the treasurer and its payer is told', ['refundOrderId' => $order->public_id, 'paymentId' => $payment->public_id]);
    }

    /**
     * Whether an order is one made at once: ordered by nobody, naming no credit, its whole amount of its
     * payment's credit awaiting a decision, and no lines. The one decider of it, read by the worker and, as
     * {@see constrainToAtOnce()}, by what refunds under way hold.
     *
     * @param  RefundOrder  $order  The order.
     */
    public static function isAtOnce(RefundOrder $order): bool
    {
        return $order->ordered_by_person_id === null && $order->ordered_by_integration_key_id === null && $order->credit_id === null
            && $order->credit_amount === $order->amount
            && ! RefundOrderLine::query()->where('refund_order_id', $order->id)->exists();
    }

    /**
     * Keep a read of orders to those made at once, as {@see isAtOnce()} says.
     *
     * @param  Builder<RefundOrder>  $query  The read of orders.
     * @return Builder<RefundOrder>
     */
    public static function constrainToAtOnce(Builder $query): Builder
    {
        return $query->whereNull('refund_orders.ordered_by_person_id')->whereNull('refund_orders.ordered_by_integration_key_id')->whereNull('refund_orders.credit_id')
            ->whereColumn('refund_orders.credit_amount', 'refund_orders.amount')
            ->whereNotExists(static function (QueryBuilder $lines): void {
                $lines->selectRaw('1')->from('refund_order_lines')->whereColumn('refund_order_lines.refund_order_id', 'refund_orders.id');
            });
    }

    /**
     * Why the money goes back: the reason the payment's credit awaiting a decision keeps, which its payer
     * was told.
     *
     * @param  Payment  $payment  The payment.
     */
    private function reasonOf(Payment $payment): string
    {
        $reason = Credit::query()->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->where('awaiting_decision', true)->orderBy('id')->value('reason');

        return is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : self::REASON;
    }
}
