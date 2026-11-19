<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Http\Resources\Ledger\LedgerPaymentDispute;
use App\Http\Resources\Ledger\LedgerPaymentRefundOrder;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\LedgerReader;
use App\Services\Purchases\Purchases;

/**
 * A payment as every operation answers it (docs/design.md PAY-5, PAY-10, PAY-11, PAY-16), one shape for
 * its read, a row of its lists and the answer of a write to it: what the ledger holds of it, the purchase
 * it paid, the charge through which a plugin here took it and the newest dispute of that charge; and, by
 * the read alone, the payment company's own id for its charge and each order to refund it that is not
 * settled yet. Each is read in a fixed number of statements, so a page of rows costs a fixed number for
 * each row.
 */
final readonly class PaymentAnswers
{
    /** The states of an order not settled yet as stored: a lapsed one is stored as awaiting confirmation. */
    private const array OPEN_STATES = [
        PaymentReportsRefundState::AwaitingConfirmation->value,
        PaymentReportsRefundState::Ordered->value,
        PaymentReportsRefundState::Sending->value,
        PaymentReportsRefundState::Pending->value,
    ];

    /**
     * @param  LedgerReader  $reader  What the ledger holds of a payment, and the admin who recorded it.
     * @param  Purchases  $purchases  The purchase a payment paid for.
     * @param  CompanyReferences  $references  The payment company's own id for a payment's charge.
     * @param  RefundOrders  $orders  Where an order stands now.
     * @param  Disputes  $disputes  Where a dispute stands now.
     * @param  IntegrationKeyService  $keys  The integration key that recorded a payment by hand.
     */
    public function __construct(
        private LedgerReader $reader,
        private Purchases $purchases,
        private CompanyReferences $references,
        private RefundOrders $orders,
        private Disputes $disputes,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * A payment as its read and the answer of a write to it give it, whole.
     *
     * @param  Payment  $payment  The payment.
     */
    public function read(Payment $payment): LedgerPayment
    {
        return $this->answer($payment, true);
    }

    /**
     * A payment as a row of a list gives it, without what is given by the read alone.
     *
     * @param  Payment  $payment  The payment.
     */
    public function row(Payment $payment): LedgerPayment
    {
        return $this->answer($payment, false);
    }

    /**
     * A payment as answered, whole or as a row.
     *
     * @param  Payment  $payment  The payment.
     * @param  bool  $whole  Whether to read what is given by the read alone.
     */
    private function answer(Payment $payment, bool $whole): LedgerPayment
    {
        $charge = $this->chargeOf($payment);
        $dispute = $charge === null ? null : Dispute::query()->where('charge_id', $charge->id)->orderByDesc('id')->first();

        return LedgerPayment::of(
            $this->reader->paymentView($payment),
            $this->reader->personId($payment->recorded_by_person_id),
            $this->purchases->paidBy($payment),
            $whole ? $this->references->of($payment) : null,
            $charge?->publicId(),
            $dispute === null ? null : new LedgerPaymentDispute($dispute->publicId(), $this->disputes->statusOf($dispute)),
            $whole ? $this->openOrders($payment) : null,
            $whole ? $this->orders->refundable($payment) : null,
            // Null before the migration that keeps the key has run, as for every payment a key did not record.
            $this->keys->publicIdOf($payment->recorded_by_integration_key_id),
        );
    }

    /**
     * The charge through which a plugin here took a payment, whatever it stands at; null for a payment
     * recorded by hand or brought by the import.
     *
     * @param  Payment  $payment  The payment.
     */
    private function chargeOf(Payment $payment): ?Charge
    {
        if ($payment->brought_by_import || $payment->method !== LedgerPaymentMethod::Plugin) {
            return null;
        }

        return Charge::query()->where('public_id', $payment->reference)->first();
    }

    /**
     * Each order to refund a payment that is not settled yet, the oldest first.
     *
     * @param  Payment  $payment  The payment.
     * @return list<LedgerPaymentRefundOrder>
     */
    private function openOrders(Payment $payment): array
    {
        $open = [];
        foreach (RefundOrder::query()->where('payment_id', $payment->id)->whereIn('state', self::OPEN_STATES)->orderBy('id')->get() as $order) {
            $state = $this->orders->stateOf($order);
            if (! $state->isSettled()) {
                $open[] = new LedgerPaymentRefundOrder($order->publicId(), $state, new Money($order->amount, $order->currency), $order->ordered_at);
            }
        }

        return $open;
    }
}
