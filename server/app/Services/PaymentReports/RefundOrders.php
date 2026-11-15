<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginWork;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\PaymentReports\CarryOutRefund;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PaidLineShare;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\PaymentReports\RefundOrderView;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Orders to give money of a payment back (docs/design.md PAY-10, PAY-50, SEC-59): ordered with the
 * amount and what goes back of each line, and confirmed by a second call, which the fresh proof is given
 * for, since a proof names an operation and the ids in its path and the amount is in neither. Nothing
 * moves at the order. The confirmation pushes the worker's job on the queue of calls to a payment company
 * ({@see RefundWorker}), which gives the money back through the plugin that took the payment, even one that
 * is history only, and records the refund on the ledger once it went back.
 *
 * Only a payment a plugin took here, through a charge that succeeded, is given back this way: one recorded
 * by hand or brought by an import is refused with `notRefundableHere`. What may go back of a line is what
 * the payment paid of it, less what the ledger's refunds and voids gave back of it and what every refund
 * confirmed and not yet settled holds of it, so two orders never give back the same money. A refund of
 * less than the charge took needs the plugin's ability to give part back. An order nobody confirms lapses
 * after the setting's days, worked out from when it was ordered, and nothing is stored. Every write takes
 * the payer's ledger lock, so an order, a confirmation and the recording of a refund never overlap. The
 * same confirmation made twice is answered with the order as it stands, and gives nothing back twice.
 */
final readonly class RefundOrders
{
    /** How long a write waits for another write of the same payer's rows, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transactions.
     * @param  NamedLock  $locks  Each payer's ledger lock.
     * @param  LedgerReader  $ledger  What a payment paid of each line.
     * @param  PluginRegistry  $registry  The plugin that took the payment.
     * @param  Dispatcher  $jobs  Pushes the worker's job.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  SettingsReader  $settings  How long an order can be confirmed in.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private LedgerReader $ledger,
        private PluginRegistry $registry,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * An order by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?RefundOrder
    {
        return RefundOrder::query()->where('public_id', $publicId)->first();
    }

    /**
     * What an order gives back of each line, in order.
     *
     * @param  RefundOrder  $order  The order.
     * @return list<RefundOrderLine>
     */
    public function linesOf(RefundOrder $order): array
    {
        return array_values(RefundOrderLine::query()->where('refund_order_id', $order->id)->orderBy('position')->get()->all());
    }

    /**
     * An order as it is read: with its payer, its payment, its lines, where it stands, its refund on the
     * ledger and its admins.
     *
     * @param  RefundOrder  $order  The order.
     *
     * @throws \LogicException When its payment or payer is not on file, which a merge, the only way a
     *                         person goes, never leaves.
     */
    public function view(RefundOrder $order): RefundOrderView
    {
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }
        $lines = [];
        $ordered = $this->linesOf($order);
        $invoiceLines = InvoiceLine::query()->whereIn('id', array_map(static fn (RefundOrderLine $line): int => $line->invoice_line_id, $ordered))->get()->keyBy('id');
        foreach ($ordered as $line) {
            $invoiceLine = $invoiceLines->get($line->invoice_line_id);
            if ($invoiceLine instanceof InvoiceLine) {
                $lines[] = ['lineId' => $invoiceLine->publicId(), 'amount' => $line->amount];
            }
        }
        $refund = Refund::query()->where('reference', $order->public_id)->first();

        return new RefundOrderView($order, $payer, $payment->publicId(), $lines, $this->stateOf($order), $refund?->publicId(), $this->ledger->personId($order->ordered_by_person_id), $this->ledger->personId($order->confirmed_by_person_id));
    }

    /**
     * Where an order stands now: as stored, or lapsed for one nobody confirmed in the setting's days.
     *
     * @param  RefundOrder  $order  The order.
     */
    public function stateOf(RefundOrder $order): PaymentReportsRefundState
    {
        return $order->state === PaymentReportsRefundState::AwaitingConfirmation && $this->hasLapsed($order) ? PaymentReportsRefundState::Lapsed : $order->state;
    }

    /**
     * Whether an order has passed the days it can be confirmed in, the one decider of it, to the second:
     * an order exactly that old has not. Whether it was confirmed is not asked here.
     *
     * @param  RefundOrder  $order  The order.
     */
    public function hasLapsed(RefundOrder $order): bool
    {
        $days = $this->settings->integer(PaymentReportsSettings::REFUND_ORDER_DAYS);

        return $order->ordered_at->getTimestamp() < $this->clock->now()->modify("-{$days} days")->getTimestamp();
    }

    /**
     * Order a refund of a payment (PAY-10): the amount, spread over the lines the payment paid in the order
     * it paid them, or given back of the lines named. Nothing moves.
     *
     * @param  Payment  $payment  The payment.
     * @param  Money  $amount  What goes back in all, tax included, above nothing.
     * @param  ?list<array{lineId: string, amount: int}>  $lines  What goes back of each line, by the line's public
     *                                                            id, adding up to the amount; null to spread it.
     * @param  string  $reason  Why.
     * @param  Person  $by  The admin who orders it.
     * @return RefundOrder|Refusal A refusal with code `notRefundableHere` for a payment no plugin took here,
     *                             `pluginNotOffered` where its plugin can no longer be asked, `currencyRefused`
     *                             for another currency, `unknownReference` for a line the payment did not
     *                             pay, `refundTooLarge` for more than is left of it, or `partRefundNotOffered`
     *                             for less than its charge took where the plugin gives back only the whole.
     *
     * @throws \LogicException When the amount is not above nothing, or the payment's payer is not on file.
     */
    public function order(Payment $payment, Money $amount, ?array $lines, string $reason, Person $by): RefundOrder|Refusal
    {
        if ($amount->amount <= 0) {
            throw new \LogicException('A refund is above nothing.');
        }

        return $this->database->transaction(function () use ($payment, $amount, $lines, $reason, $by): RefundOrder|Refusal {
            $this->lockPayer($payment);
            $charge = $this->chargeOf($payment);
            if ($charge === null) {
                return self::notRefundableHere();
            }
            $plugin = $this->offered($charge);
            if ($plugin instanceof Refusal) {
                return $plugin;
            }
            if ($amount->currency !== $payment->currency) {
                return new Refusal(RefusalCode::CurrencyRefused, "A refund of this payment is in {$payment->currency}.", 'A refund is in the currency of the payment it gives back of.', ['amount.currency' => "The payment's currency is {$payment->currency}."]);
            }
            $parts = $lines === null ? $this->spread($payment, $amount->amount) : $this->named($payment, $lines);
            if ($parts instanceof Refusal) {
                return $parts;
            }
            if ($amount->amount < $charge->amount && ! $plugin->can(PaymentAbility::RefundsInPart)) {
                $whole = LedgerAmounts::words(new Money($charge->amount, $charge->currency));

                return new Refusal(RefusalCode::PartRefundNotOffered, "The payment company that took this payment gives back only the whole of it, {$whole}.", 'The plugin does not declare '.PaymentAbility::RefundsInPart->value.' (PAY-10).');
            }
            $order = new RefundOrder([
                'payment_id' => $payment->id,
                'charge_id' => $charge->id,
                'plugin_id' => $charge->plugin_id,
                'person_id' => $payment->payer_person_id,
                'amount' => $amount->amount,
                'currency' => $amount->currency,
                'reason' => $reason,
                'ordered_by_person_id' => $by->id,
                'ordered_at' => $this->clock->now(),
                'state' => PaymentReportsRefundState::AwaitingConfirmation,
            ]);
            $order->save();
            foreach ($parts as $position => [$line, $back]) {
                (new RefundOrderLine(['refund_order_id' => $order->id, 'invoice_line_id' => $line->id, 'position' => $position, 'amount' => $back]))->save();
            }
            $this->log->info('Refund ordered, waiting for its confirmation', ['refundOrderId' => $order->public_id, 'paymentId' => $payment->public_id]);

            return $order;
        });
    }

    /**
     * Confirm an order (PAY-10, SEC-59): it is ordered at its payment company, and the worker's job pushed.
     * An order confirmed before is answered as it stands.
     *
     * @param  RefundOrder  $order  The order.
     * @param  Person  $by  The admin who confirms it.
     * @return RefundOrder|Refusal A refusal with code `refundOrderLapsed` for an order that has lapsed, or
     *                             `refundTooLarge` where what it gives back is no longer left of its payment.
     *
     * @throws \LogicException When its payment is not on file, which a foreign key prevents.
     */
    public function confirm(RefundOrder $order, Person $by): RefundOrder|Refusal
    {
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();

        return $this->database->transaction(function () use ($order, $by, $payment): RefundOrder|Refusal {
            $this->lockPayer($payment);
            $fresh = RefundOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($fresh->state !== PaymentReportsRefundState::AwaitingConfirmation) {
                return $fresh;
            }
            if ($this->hasLapsed($fresh)) {
                $days = $this->settings->integer(PaymentReportsSettings::REFUND_ORDER_DAYS);

                return new Refusal(RefusalCode::RefundOrderLapsed, "That refund was ordered more than {$days} days ago and can no longer be confirmed. Order it again.", "An order to give money back can be confirmed for {$days} days after it is ordered.");
            }
            $left = $this->leftOf($payment);
            foreach ($this->linesOf($fresh) as $line) {
                if ($line->amount > ($left[$line->invoice_line_id] ?? 0)) {
                    return self::tooLarge();
                }
            }
            $fresh->fill(['state' => PaymentReportsRefundState::Ordered, 'confirmed_by_person_id' => $by->id, 'confirmed_at' => $this->clock->now()]);
            $fresh->save();
            $this->jobs->dispatch((new CarryOutRefund($fresh->public_id))->onQueue($this->queue->name));
            $this->log->info('Refund confirmed and ordered at its payment company', ['refundOrderId' => $fresh->public_id]);

            return $fresh;
        });
    }

    /**
     * What is left to give back of each line a payment paid, by the line's row key: what it paid of the
     * line, less what a void gave back of it, what the ledger's refunds of the payment gave back, and what
     * each refund of it confirmed and not yet settled holds. Read under the payer's lock to be relied on.
     *
     * @param  Payment  $payment  The payment.
     * @return array<int, int> In minor units, in the order the payment paid the lines.
     */
    public function leftOf(Payment $payment): array
    {
        $refunded = RefundLine::query()->whereIn('refund_id', Refund::query()->select('id')->where('payment_id', $payment->id))
            ->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->pluck('amount', 'invoice_line_id')->all();
        $underWay = array_map(static fn (PaymentReportsRefundState $state): string => $state->value, array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => $state->isUnderWay())));
        $held = RefundOrderLine::query()->whereIn('refund_order_id', RefundOrder::query()->select('id')->where('payment_id', $payment->id)->whereIn('state', $underWay))
            ->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->pluck('amount', 'invoice_line_id')->all();
        $left = [];
        foreach ($this->ledger->paymentView($payment)->paid as $share) {
            $key = $share->line->id;
            $left[$key] = ($left[$key] ?? 0) + $share->amount;
        }
        foreach ($left as $key => $amount) {
            $left[$key] = max(0, $amount - (int) ($refunded[$key] ?? 0) - (int) ($held[$key] ?? 0));
        }

        return $left;
    }

    /**
     * Spread an amount over what is left of each line a payment paid, in the order it paid them.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What goes back, in minor units.
     * @return list<array{0: InvoiceLine, 1: int}>|Refusal A refusal with code `refundTooLarge` for more than is left.
     */
    public function spread(Payment $payment, int $amount): array|Refusal
    {
        $left = $this->leftOf($payment);
        $lines = $this->paidLines($payment);
        $parts = [];
        $rest = $amount;
        foreach ($left as $key => $room) {
            $back = min($room, $rest);
            if ($back > 0 && isset($lines[$key])) {
                $parts[] = [$lines[$key], $back];
                $rest -= $back;
            }
        }

        return $rest > 0 ? self::tooLarge() : $parts;
    }

    /**
     * The charge through which a plugin here took a payment, which succeeded; null for a payment recorded by
     * hand, brought by an import, or with no such charge.
     *
     * @param  Payment  $payment  The payment.
     */
    public function chargeOf(Payment $payment): ?Charge
    {
        if ($payment->brought_by_import || $payment->method !== LedgerPaymentMethod::Plugin || $payment->plugin === null) {
            return null;
        }
        $charge = Charge::query()->where('public_id', $payment->reference)->first();

        return $charge !== null && $charge->state === PaymentsChargeState::Succeeded && $charge->company_reference !== null ? $charge : null;
    }

    /**
     * Take the payer's ledger lock for the transaction.
     *
     * @param  Payment  $payment  The payment.
     *
     * @throws \RuntimeException When another write holds it too long.
     */
    public function lockPayer(Payment $payment): void
    {
        $payer = (int) Payment::query()->whereKey($payment->id)->value('payer_person_id');
        if (! $this->locks->takeForTransaction(Ledger::payerLock($payer), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of this payer\'s ledger rows took too long.');
        }
    }

    /**
     * The parts the lines named give back.
     *
     * @param  Payment  $payment  The payment.
     * @param  list<array{lineId: string, amount: int}>  $lines  What goes back of each line.
     * @return list<array{0: InvoiceLine, 1: int}>|Refusal A refusal with code `unknownReference` for a line the
     *                                                     payment did not pay, or `refundTooLarge` for more than is left of one.
     */
    private function named(Payment $payment, array $lines): array|Refusal
    {
        $paid = [];
        foreach ($this->paidLines($payment) as $line) {
            $paid[$line->public_id] = $line;
        }
        $left = $this->leftOf($payment);
        $parts = [];
        foreach ($lines as $place => $named) {
            $line = $paid[$named['lineId']] ?? null;
            if ($line === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That line is not one this payment paid.', 'A refund gives back only of the lines its payment paid.', ["lines.{$place}.lineId" => 'Not a line this payment paid.']);
            }
            if ($named['amount'] > ($left[$line->id] ?? 0)) {
                return self::tooLarge();
            }
            $parts[] = [$line, $named['amount']];
        }

        return $parts;
    }

    /**
     * The lines a payment paid, by row key.
     *
     * @param  Payment  $payment  The payment.
     * @return array<int, InvoiceLine>
     */
    private function paidLines(Payment $payment): array
    {
        $lines = [];
        foreach ($this->ledger->paymentView($payment)->paid as $share) {
            /** @var PaidLineShare $share */
            $lines[$share->line->id] = $share->line;
        }

        return $lines;
    }

    /**
     * The plugin that took a charge, as installed, while it can still be asked to give money back.
     *
     * @param  Charge  $charge  The charge.
     * @return InstalledPlugin|Refusal A refusal with code `pluginNotOffered` where it cannot.
     */
    private function offered(Charge $charge): InstalledPlugin|Refusal
    {
        $publicId = PluginRecord::query()->whereKey($charge->plugin_id)->value('public_id');
        $installed = is_string($publicId) ? $this->registry->find($publicId) : null;
        $handed = $installed === null ? null : $this->registry->paymentPlugin($installed, PluginWork::Past);
        if ($installed === null || $handed instanceof Refusal) {
            return new Refusal(RefusalCode::PluginNotOffered, 'The payment company that took this payment cannot be asked to give it back now.', 'A refund goes through the plugin that took the payment, while it is installed and not switched off (PAY-50).');
        }

        return $installed;
    }

    /**
     * The refusal of a payment no plugin took here.
     */
    private static function notRefundableHere(): Refusal
    {
        return new Refusal(RefusalCode::NotRefundableHere, 'This payment was not taken by a payment company here, so it cannot be given back through one. Give it back the way it was paid.', 'Only a payment a plugin took here, through a charge that succeeded, is refunded through its plugin (PAY-50).');
    }

    /**
     * The refusal of a refund larger than what is left.
     */
    private static function tooLarge(): Refusal
    {
        return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to give back.', 'What may go back of a line is what the payment paid of it, less what refunds, voids and refunds under way gave back or hold.');
    }
}
