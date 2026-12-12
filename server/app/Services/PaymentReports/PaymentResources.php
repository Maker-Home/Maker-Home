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
 * settled yet. A page of rows reads each fact once for the page, so it costs what one row does.
 */
final readonly class PaymentResources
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
     * @param  ProviderReferences  $references  The payment company's own id for a payment's charge.
     * @param  RefundOrders  $orders  Where an order stands now.
     * @param  Disputes  $disputes  Where a dispute stands now.
     * @param  IntegrationKeyService  $keys  The integration key that recorded a payment by hand.
     */
    public function __construct(
        private LedgerReader $reader,
        private Purchases $purchases,
        private ProviderReferences $references,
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
        return $this->getResources([$payment], true)[0];
    }

    /**
     * A payment as a row of a list gives it, without what is given by the read alone.
     *
     * @param  Payment  $payment  The payment.
     */
    public function row(Payment $payment): LedgerPayment
    {
        return $this->rows([$payment])[0];
    }

    /**
     * Some payments as the rows of a list give them, in the order given, each fact read once for them all.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return list<LedgerPayment>
     */
    public function rows(array $payments): array
    {
        return $this->getResources($payments, false);
    }

    /**
     * Payments as answered, whole or as rows, in the order given: what the ledger holds of each, its
     * purchase, its charge and the newest dispute of that charge, and the people and keys that recorded
     * them, each read once for them all; what the read alone gives is read for each.
     *
     * @param  list<Payment>  $payments  The payments.
     * @param  bool  $whole  Whether to read what is given by the read alone.
     * @return list<LedgerPayment>
     */
    private function getResources(array $payments, bool $whole): array
    {
        if ($payments === []) {
            return [];
        }
        $views = $this->reader->paymentViews($payments);
        $charges = $this->chargesOf($payments);
        $disputes = [];
        foreach (Dispute::query()->whereIn('charge_id', array_values(array_map(static fn (Charge $charge): int => $charge->id, $charges)))->orderByDesc('id')->get() as $dispute) {
            $disputes[$dispute->charge_id] ??= $dispute;
        }
        $statuses = $this->disputes->statusesOf(array_values($disputes));
        $recordedBy = $this->reader->personIds(array_map(static fn (Payment $payment): ?int => $payment->recorded_by_person_id, $payments));
        $purchases = $this->purchases->paidByEach($payments);
        // Null before the migration that keeps the key has run, as for every payment a key did not record.
        $keys = $this->keys->referencesOf(array_map(static fn (Payment $payment): ?int => $payment->recorded_by_integration_key_id, $payments));

        $resources = [];
        foreach ($payments as $payment) {
            $charge = $charges[$payment->id] ?? null;
            $dispute = $charge === null ? null : ($disputes[$charge->id] ?? null);
            $resources[] = LedgerPayment::of(
                $views[$payment->id],
                $payment->recorded_by_person_id === null ? null : ($recordedBy[$payment->recorded_by_person_id] ?? null),
                $purchases[$payment->id] ?? null,
                $whole ? $this->references->of($payment) : null,
                $charge?->publicId(),
                $dispute === null ? null : new LedgerPaymentDispute($dispute->publicId(), $statuses[$dispute->id]),
                $whole ? $this->openOrders($payment) : null,
                $whole ? $this->orders->refundable($payment) : null,
                $payment->recorded_by_integration_key_id === null ? null : ($keys[$payment->recorded_by_integration_key_id] ?? null),
            );
        }

        return $resources;
    }

    /**
     * The charge through which a plugin here took each of some payments, whatever it stands at; a payment
     * recorded by hand or brought by the import has none.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, Charge> By the payment's row key; a payment with no charge is left out.
     */
    private function chargesOf(array $payments): array
    {
        $taken = array_values(array_filter($payments, static fn (Payment $payment): bool => ! $payment->brought_by_import && $payment->method === LedgerPaymentMethod::Plugin));
        if ($taken === []) {
            return [];
        }
        $charges = Charge::query()->whereIn('public_id', array_values(array_unique(array_map(static fn (Payment $payment): string => $payment->reference, $taken))))->get()->keyBy('public_id');
        $of = [];
        foreach ($taken as $payment) {
            $charge = $charges->get($payment->reference);
            if ($charge instanceof Charge) {
                $of[$payment->id] = $charge;
            }
        }

        return $of;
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
