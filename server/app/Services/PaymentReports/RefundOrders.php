<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\PaymentReports\CarryOutRefund;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\MoneyImport;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\StuckAge;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PaidLineShare;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaidOfLines;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\PaymentReports\RefundOrderView;
use App\Support\PaymentReports\RefundSource;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Orders to give money of a payment back (PAY-10, PAY-41, PAY-50, SEC-59): recorded with the amount and what
 * goes back of each line, confirmed by a second call, and carried out by the worker on the queue of calls to
 * a payment company ({@see RefundWorker}).
 *
 * Nothing moves at the order, and the confirmation is the call the reauthentication is given for, since a
 * reauthentication names an operation and the ids in its path and the amount is in neither. Every write takes
 * the ledger lock of the payer and of every payer of the lines the payment paid, in the order of their keys
 * ({@see Ledger::lockPayersOf()}), so an order, a confirmation, the recording of a refund and a void of one of
 * those lines never overlap, and the same confirmation made twice is answered with the order as it stands.
 * What refunds under way hold is answered to the ledger's writer, which voids no line and releases no credit
 * that one holds ({@see RefundHolds}).
 */
final readonly class RefundOrders
{
    /** How long a write waits for another write of the same payer's rows, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transactions. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each payer's ledger lock.
     * @param  LedgerReader  $ledger  What a payment paid of each line.
     * @param  PluginRegistry  $registry  The plugin that took the payment.
     * @param  ImportedPaymentDetails  $imported  The payment company's id for a payment that the import brought.
     * @param  Dispatcher  $jobs  Pushes the worker's job.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  SettingsReader  $settings  How long an order can be confirmed in, and the plugin of each import source's payments.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  StuckAge  $stuck  Whether an order is stuck.
     * @param  RefundHolds  $holds  What refunds under way hold of a payment's credit and of a line.
     * @param  Ledger  $writer  The lock of every payer of the lines an order gives back of.
     * @param  IntegrationKeyService  $keys  The integration keys that ordered and confirmed an order.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  RefundCreditOnFailureColumn  $creditOnFailureColumn  Whether the column that keeps whether an order's money becomes credit where it fails is there.
     * @param  PluginRecords  $pluginRecords  Holds the order's plugin on while a confirmation is made.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private LedgerReader $ledger,
        private PluginRegistry $registry,
        private ImportedPaymentDetails $imported,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private RefundHolds $holds,
        private StuckAge $stuck,
        private Ledger $writer,
        private IntegrationKeyService $keys,
        private KeyColumns $keyColumns,
        private RefundCreditOnFailureColumn $creditOnFailureColumn,
        private PluginRecords $pluginRecords,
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
        return $this->views([$order])[0];
    }

    /**
     * Some orders as they are read, as {@see view()} reads one, in their order: their payments, payers, lines,
     * refunds, admins and keys read once for them all, so a page of orders costs what a page of one does (API-5).
     *
     * @param  list<RefundOrder>  $orders  The orders.
     * @return list<RefundOrderView>
     *
     * @throws \LogicException When an order's payment or payer is not on file, which a merge, the only way a
     *                         person goes, never leaves.
     */
    public function views(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $orderKeys = array_map(static fn (RefundOrder $order): int => $order->id, $orders);
        /** @var array<int, Payment> $payments */
        $payments = Payment::query()->whereKey(array_values(array_unique(array_map(static fn (RefundOrder $order): int => $order->payment_id, $orders))))->get()->keyBy('id')->all();
        /** @var array<int, Person> $payers */
        $payers = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments))))->get()->keyBy('id')->all();
        /** @var array<int, list<RefundOrderLine>> $orderedLines */
        $orderedLines = [];
        foreach (RefundOrderLine::query()->whereIn('refund_order_id', $orderKeys)->orderBy('position')->get() as $line) {
            $orderedLines[$line->refund_order_id][] = $line;
        }
        $invoiceLineKeys = [];
        foreach ($orderedLines as $lines) {
            foreach ($lines as $line) {
                $invoiceLineKeys[] = $line->invoice_line_id;
            }
        }
        $invoiceLines = InvoiceLine::query()->whereIn('id', array_values(array_unique($invoiceLineKeys)))->get()->keyBy('id');
        /** @var array<string, Refund> $refunds */
        $refunds = [];
        foreach (Refund::query()->whereIn('reference', array_map(static fn (RefundOrder $order): string => $order->public_id, $orders))->orderBy('id')->get() as $refund) {
            $refunds[$refund->reference] ??= $refund;
        }
        $admins = $this->ledger->personIds([...array_map(static fn (RefundOrder $order): ?int => $order->ordered_by_person_id, $orders), ...array_map(static fn (RefundOrder $order): ?int => $order->confirmed_by_person_id, $orders)]);
        $keys = $this->keys->referencesOf([...array_map(static fn (RefundOrder $order): ?int => $order->ordered_by_integration_key_id, $orders), ...array_map(static fn (RefundOrder $order): ?int => $order->confirmed_by_integration_key_id, $orders)]);
        $views = [];
        foreach ($orders as $order) {
            $payment = $payments[$order->payment_id] ?? throw (new ModelNotFoundException)->setModel(Payment::class, [$order->payment_id]);
            $payer = $payers[$payment->payer_person_id] ?? null;
            if ($payer === null) {
                throw new \LogicException('A payment\'s payer is always on file.');
            }
            $lines = [];
            foreach ($orderedLines[$order->id] ?? [] as $line) {
                $invoiceLine = $invoiceLines->get($line->invoice_line_id);
                if ($invoiceLine instanceof InvoiceLine) {
                    $lines[] = ['lineId' => $invoiceLine->publicId(), 'amount' => $line->amount];
                }
            }
            $refund = $refunds[$order->public_id] ?? null;
            $views[] = new RefundOrderView($order, $payer, $payment->publicId(), $lines, $this->stateOf($order), $refund?->publicId(), $order->ordered_by_person_id === null ? null : $admins[$order->ordered_by_person_id] ?? null, $order->confirmed_by_person_id === null ? null : $admins[$order->confirmed_by_person_id] ?? null, $order->ordered_by_integration_key_id === null ? null : $keys[$order->ordered_by_integration_key_id] ?? null, $order->confirmed_by_integration_key_id === null ? null : $keys[$order->confirmed_by_integration_key_id] ?? null, $this->stuck->refund($order));
        }

        return $views;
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
        return $order->ordered_at->getTimestamp() < $this->lapsedBefore()->getTimestamp();
    }

    /**
     * The moment, to the second, before which an order not confirmed has lapsed: now, less the setting's
     * days. A list keeps to lapsed orders, or to those not, by it.
     */
    public function lapsedBefore(): \DateTimeImmutable
    {
        $days = $this->settings->integer(PaymentReportsSettings::REFUND_ORDER_DAYS);

        return new \DateTimeImmutable('@'.$this->clock->now()->modify("-{$days} days")->getTimestamp());
    }

    /**
     * Order a refund of a payment (PAY-10, PAY-24): with no lines named, the amount is taken first from what
     * the payment left as credit awaiting a decision, and only the rest is spread over the lines it paid in
     * the order it paid them; or it is given back of the lines named. Nothing moves.
     *
     * @param  Payment  $payment  The payment.
     * @param  Money  $amount  What goes back in all, tax included, above nothing.
     * @param  ?list<array{lineId: string, amount: int}>  $lines  What goes back of each line, by the line's public
     *                                                            id, adding up to the amount; null to spread it.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  The admin or the integration key who orders it; the system for a refund it
     *                       orders itself, as the refund of a registration that a session no person canceled
     *                       reaches (EVT-8).
     * @param  bool  $movesPaidThroughBack  Whether the term it gives back stops counting toward the
     *                                      paid-through day once the money went back (PAY-10).
     * @param  ?Credit  $credit  A credit of the payer it pays out through the payment, as a move down made
     *                           now pays out the credit it left (PAY-41): the whole amount is then of it,
     *                           with no lines; null for an ordinary refund.
     * @param  bool  $ofAwaitingCredit  Whether the whole amount is of the payment's credit awaiting a decision
     *                                  alone, with no lines and no credit named, whether or not the payment paid
     *                                  lines, as a refund at once orders it ({@see AutomaticRefunds}); false
     *                                  for every other order.
     * @param  bool  $creditOnFailure  Whether what it gives back becomes credit the payer can spend where it
     *                                 fails, as for a person's own cancel of a registration (EVT-7); false for
     *                                 every other order. Kept only where its column is there.
     * @return RefundOrder|Refusal A refusal with code `notRefundableHere` for a payment not taken through a
     *                             plugin here, `paymentDisputed` for one whose charge is disputed, open or
     *                             lost, `pluginNotOffered` where its plugin cannot be asked now,
     *                             `currencyRefused` for another currency, `unknownReference` for a line the
     *                             payment did not pay, `refundTooLarge` for more than is left of it, of the
     *                             credit named, of the credit awaiting a decision for an order of it alone,
     *                             or of what the payment still holds, `partRefundNotOffered`
     *                             for less than its charge took where the plugin gives back only the whole,
     *                             `paidThroughStays` for a yes to moving the paid-through day back on
     *                             anything but the whole of a term's dues, or `notFound` for a payer merged
     *                             into another person while it was on its way.
     *
     * @throws \LogicException When the amount is not above nothing, the payment's payer is not on file, or a
     *                         credit is named with lines, with a yes to moving the paid-through day back, or
     *                         of another payer, or an order of the awaiting credit alone names lines, a credit
     *                         or a yes to moving the paid-through day back.
     */
    public function order(Payment $payment, Money $amount, ?array $lines, string $reason, ActedBy $by, bool $movesPaidThroughBack = false, ?Credit $credit = null, bool $ofAwaitingCredit = false, bool $creditOnFailure = false): RefundOrder|Refusal
    {
        if ($amount->amount <= 0) {
            throw new \LogicException('A refund is above nothing.');
        }
        if ($credit !== null && ($lines !== null || $movesPaidThroughBack || $credit->payer_person_id !== $payment->payer_person_id)) {
            throw new \LogicException('A refund that pays out a credit of its payment\'s payer names no line and moves no paid-through day.');
        }
        if ($ofAwaitingCredit && ($lines !== null || $credit !== null || $movesPaidThroughBack)) {
            throw new \LogicException('A refund of the credit awaiting a decision alone names no line, no credit and moves no paid-through day.');
        }

        return $this->connections->connection()->transaction(function () use ($payment, $amount, $lines, $reason, $by, $movesPaidThroughBack, $credit, $ofAwaitingCredit, $creditOnFailure): RefundOrder|Refusal {
            if (! $this->lockPayersOf($payment)) {
                return StandardRefusals::notFound();
            }
            $from = $this->sourceOf($payment);
            if ($from instanceof Refusal) {
                return $from;
            }
            $plugin = $from->plugin;
            if ($this->disputed($from->charge)) {
                return self::disputedRefusal();
            }
            if ($amount->currency !== $payment->currency) {
                return new Refusal(RefusalCode::CurrencyRefused, "A refund of this payment is in {$payment->currency}.", 'A refund is in the currency of the payment it gives back of.', ['amount.currency' => "The payment's currency is {$payment->currency}."]);
            }
            if ($amount->amount > $this->stillHolds($payment)) {
                return self::tooLarge();
            }
            if ($ofAwaitingCredit) {
                $fromCredit = $amount->amount;
                $parts = $fromCredit > $this->creditLeftOf($payment) ? self::tooLarge() : [];
            } elseif ($credit !== null) {
                $fromCredit = $amount->amount;
                $parts = $fromCredit > $this->namedCreditLeft($payment, $credit) ? self::tooLarge() : [];
            } elseif ($lines === null) {
                // A line that was given keeps its money, so the credit awaiting a decision goes back first; a credit
                // released is the payer's to spend and is not the payment's to give back (PAY-10).
                $fromCredit = min($amount->amount, $this->creditLeftOf($payment));
                $parts = $fromCredit < $amount->amount ? $this->spread($payment, $amount->minus(new Money($fromCredit, $amount->currency))->amount) : [];
            } else {
                $fromCredit = $this->paidLines($payment) === [] ? $amount->amount : 0;
                $parts = $fromCredit > $this->creditLeftOf($payment) ? self::tooLarge() : $this->named($payment, $lines);
            }
            if ($parts instanceof Refusal) {
                return $parts;
            }
            if ($amount->amount < $from->charged->amount && ! $plugin->can(PaymentAbility::RefundsInPart)) {
                $whole = LedgerAmounts::words($from->charged);

                return new Refusal(RefusalCode::PartRefundNotOffered, "The payment company this payment was charged through refunds only the whole of it, {$whole}.", 'The plugin does not declare '.PaymentAbility::RefundsInPart->value.' (PAY-10).');
            }
            if ($movesPaidThroughBack && ! $this->givesBackWholeTerms($parts)) {
                return new Refusal(RefusalCode::PaidThroughStays, 'The paid-through day moves back only when the whole of a membership term\'s dues is refunded. Refund the whole term, or leave the day where it is.', 'A yes to moving the paid-through day back is taken only where every line the refund gives back is a membership term, given back whole (PAY-10).');
            }
            $order = new RefundOrder([
                'payment_id' => $payment->id,
                'charge_id' => $from->charge?->id,
                'charge_provider_reference' => $from->charge === null ? $from->providerReference : null,
                'plugin_id' => $from->pluginRecordId,
                'person_id' => $payment->payer_person_id,
                'amount' => $amount->amount,
                'credit_amount' => $fromCredit,
                'credit_id' => $credit?->id,
                'currency' => $amount->currency,
                'reason' => $reason,
                ...$this->keyColumns->columns($by, 'refund_orders', 'ordered'),
                'ordered_at' => $this->clock->now(),
                'state' => PaymentReportsRefundState::AwaitingConfirmation,
                'moves_paid_through_back' => $movesPaidThroughBack,
                ...($this->creditOnFailureColumn->isThere() ? ['credit_on_failure' => $creditOnFailure] : []),
            ]);
            $order->save();
            foreach ($parts as $position => [$line, $back]) {
                (new RefundOrderLine(['refund_order_id' => $order->id, 'invoice_line_id' => $line->id, 'position' => $position, 'amount' => $back]))->save();
            }
            $this->log->info('Refund ordered, waiting for its confirmation', ['refundOrderId' => $order->public_id, 'paymentId' => $payment->public_id, 'imported' => $from->charge === null, 'movesPaidThroughBack' => $movesPaidThroughBack, 'creditId' => $credit?->public_id]);

            return $order;
        });
    }

    /**
     * Confirm an order (PAY-10, SEC-59): it is ordered at its payment company, and the worker's job pushed.
     * An order confirmed before is answered as it stands. An order nobody ordered is confirmed by nobody,
     * the system's own act; one a person or a key ordered is confirmed by a person or a key.
     *
     * @param  RefundOrder  $order  The order.
     * @param  ActedBy  $by  The admin or the integration key who confirms it; the system for an order nobody ordered.
     * @return RefundOrder|Refusal A refusal with code `refundOrderLapsed` for an order that has lapsed,
     *                             `paymentDisputed` where its payment's charge was disputed since it was
     *                             ordered, `refundTooLarge` where what it gives back is not left
     *                             of its payment, of the credit it names, or of what its payment still holds,
     *                             `pluginNotOffered` where the plugin that took the payment is switched off,
     *                             or `notFound` for a payer merged into another person while it was on its way.
     *
     * @throws \LogicException When its payment is not on file, which a foreign key prevents, or when an
     *                         order a person or a key ordered is confirmed by nobody.
     */
    public function confirm(RefundOrder $order, ActedBy $by): RefundOrder|Refusal
    {
        if ($by->isSystem() && ($order->ordered_by_person_id !== null || $order->ordered_by_integration_key_id !== null)) {
            throw new \LogicException('A refund a person or a key ordered is confirmed by a person or a key.');
        }
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();

        return $this->connections->connection()->transaction(function () use ($order, $by, $payment): RefundOrder|Refusal {
            // The plugin's row first, before the payers' locks and rows, so it is not switched off before this commits (INT-15).
            $pluginOn = $this->pluginRecords->isOnForTransaction($order->plugin_id);
            if (! $this->lockPayersOf($payment)) {
                return StandardRefusals::notFound();
            }
            $fresh = RefundOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($fresh->state !== PaymentReportsRefundState::AwaitingConfirmation) {
                return $fresh;
            }
            if (! $pluginOn) {
                return self::pluginOffRefusal();
            }
            if ($this->hasLapsed($fresh)) {
                $days = $this->settings->integer(PaymentReportsSettings::REFUND_ORDER_DAYS);

                return new Refusal(RefusalCode::RefundOrderLapsed, "That refund was ordered more than {$days} days ago and can no longer be confirmed. Order it again.", "An order to give money back can be confirmed for {$days} days after it is ordered.");
            }
            if ($this->disputed($fresh->charge_id === null ? null : Charge::query()->whereKey($fresh->charge_id)->first())) {
                return self::disputedRefusal();
            }
            $left = $this->leftOf($payment);
            foreach ($this->linesOf($fresh) as $line) {
                if ($line->amount > ($left[$line->invoice_line_id] ?? 0)) {
                    return self::tooLarge();
                }
            }
            $credit = $fresh->credit_id === null ? null : Credit::query()->whereKey($fresh->credit_id)->first();
            if ($fresh->credit_amount > ($fresh->credit_id === null ? $this->creditLeftOf($payment) : ($credit === null ? 0 : $this->namedCreditLeft($payment, $credit)))) {
                return self::tooLarge();
            }
            if ($fresh->amount > $this->stillHolds($payment)) {
                return self::tooLarge();
            }
            $fresh->fill(['state' => PaymentReportsRefundState::Ordered, ...$this->keyColumns->columns($by, 'refund_orders', 'confirmed'), 'confirmed_at' => $this->clock->now()]);
            $fresh->save();
            $this->jobs->dispatch((new CarryOutRefund($fresh->public_id))->onQueue($this->queue->name));
            $this->log->info('Refund confirmed and ordered at its payment company', ['refundOrderId' => $fresh->public_id]);

            return $fresh;
        });
    }

    /**
     * What is left to give back of each line a payment paid, by the line's row key: what it paid of the
     * line, less what a void gave back of it, what the ledger's refunds of the payment gave back, and what
     * each refund of it under way holds; and never more than what was paid of the line
     * by anyone, less what refunds of any payment and the later lines that give back part of it gave back,
     * and what every refund of it under way holds (PAY-10, PAY-16, PAY-42). Read under the lock of the line's
     * payers to be relied on.
     *
     * @param  Payment  $payment  The payment.
     * @return array<int, int> In minor units, in the order the payment paid the lines.
     */
    public function leftOf(Payment $payment): array
    {
        return $this->leftOfEach([$payment])[$payment->id] ?? [];
    }

    /**
     * What is left to give back of each line each of some payments paid, as {@see leftOf()} answers for
     * one, read in a fixed number of statements however many payments there are.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, array<int, int>> By the payment's row key: in minor units, by the line's row key,
     *                                     in the order the payment paid the lines.
     */
    public function leftOfEach(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Payment $payment): int => $payment->id, $payments)));
        $refunded = [];
        foreach (RefundLine::query()->join('refunds', 'refunds.id', '=', 'refund_lines.refund_id')->whereIn('refunds.payment_id', $keys)
            ->selectRaw('refunds.payment_id, refund_lines.invoice_line_id, sum(refund_lines.amount) as amount')->groupBy('refunds.payment_id', 'refund_lines.invoice_line_id')->get() as $row) {
            $refunded[(int) $row->getAttribute('payment_id')][(int) $row->getAttribute('invoice_line_id')] = (int) $row->getAttribute('amount');
        }
        $underWay = array_map(static fn (PaymentReportsRefundState $state): string => $state->value, array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => $state->isUnderWay())));
        $held = [];
        foreach (RefundOrderLine::query()->join('refund_orders', 'refund_orders.id', '=', 'refund_order_lines.refund_order_id')->whereIn('refund_orders.payment_id', $keys)->whereIn('refund_orders.state', $underWay)
            ->selectRaw('refund_orders.payment_id, refund_order_lines.invoice_line_id, sum(refund_order_lines.amount) as amount')->groupBy('refund_orders.payment_id', 'refund_order_lines.invoice_line_id')->get() as $row) {
            $held[(int) $row->getAttribute('payment_id')][(int) $row->getAttribute('invoice_line_id')] = (int) $row->getAttribute('amount');
        }
        // A void gives the payment's share of a line back as credit, so it comes off what the payment paid of
        // the line once, as the payment's own view of the ledger counts it.
        $givenBack = [];
        foreach (Credit::query()->whereIn('from_payment_id', $keys)->whereNotNull('given_back_of_line_id')
            ->selectRaw('from_payment_id, given_back_of_line_id, sum(amount) as amount')->groupBy('from_payment_id', 'given_back_of_line_id')->get() as $row) {
            $givenBack[(int) $row->getAttribute('from_payment_id')][(int) $row->getAttribute('given_back_of_line_id')] = (int) $row->getAttribute('amount');
        }
        $allocations = [];
        foreach (PaymentAllocation::query()->whereIn('payment_id', $keys)->orderBy('id')->get() as $allocation) {
            $allocations[] = ['payment' => (int) $allocation->payment_id, 'line' => $allocation->invoice_line_id, 'amount' => $allocation->amount];
        }
        $paid = PaidOfLines::of($allocations, $givenBack);
        $lineKeys = array_values(array_unique(array_merge([], ...array_map(array_keys(...), array_values($paid)))));
        $figures = $this->ledger->figures($lineKeys);
        $heldOfLine = $this->holds->heldOfLines($lineKeys);
        $left = [];
        foreach ($keys as $payment) {
            $left[$payment] = [];
            foreach ($paid[$payment] ?? [] as $line => $amount) {
                if (! isset($figures[$line])) {
                    continue;
                }
                $standing = $figures[$line]->standing() - ($heldOfLine[$line] ?? 0);
                $left[$payment][$line] = max(0, min($amount - ($refunded[$payment][$line] ?? 0) - ($held[$payment][$line] ?? 0), $standing));
            }
        }

        return $left;
    }

    /**
     * What may go back of the credit a payment left awaiting a decision: what of it still awaits, less what
     * every refund of it under way holds. A credit released is the payer's to spend, and is not given back
     * as the payment's. Read under the payer's lock to be relied on.
     *
     * @param  Payment  $payment  The payment.
     */
    public function creditLeftOf(Payment $payment): int
    {
        $awaiting = array_sum(array_map(static fn (array $credit): int => $credit['awaiting'] ? $credit['left'] : 0, $this->ledger->creditsOf($payment)));

        return max(0, $awaiting - $this->holds->getCreditHeld($payment));
    }

    /**
     * What a payment still holds to give back in all: its amount, less what its refunds on the ledger gave
     * back, and what its orders under way hold. No order gives back more than this, whatever it gives back
     * of (PAY-10). Read under the payer's lock to be relied on.
     *
     * @param  Payment  $payment  The payment.
     */
    public function stillHolds(Payment $payment): int
    {
        $given = 0;
        foreach (Refund::query()->where('payment_id', $payment->id)->get() as $refund) {
            $given += $this->ledger->refundTotal($refund);
        }
        $underWay = (int) RefundOrder::query()->where('payment_id', $payment->id)->whereIn('state', RefundHolds::underWay())->sum('amount');

        return max(0, $payment->amount - $given - $underWay);
    }

    /**
     * What of an amount a credit of a line can go back to the payment method that paid the line, and
     * through which payment (PAY-41): of the payments of the payer that paid the line, or paid the line that
     * a credit line that paid it gives back part of, as the term's payment paid for a change made earlier in
     * the term ({@see paymentsOf()}), the newest first, the
     * first that this part can refund here, not disputed, through a plugin that can be asked and that gives
     * back a part where less than its charge goes back; the amount is the least of the amount asked, what
     * that is left of the line that payment paid ({@see leftOf()}), and what the payment still holds. Null where no payment can take any: the amount stays as credit.
     * Read under the payer's lock to be relied on.
     *
     * @param  InvoiceLine  $line  The line whose payment the money goes back to.
     * @param  Person  $payer  Whose payment it must be.
     * @param  int  $amount  What would go back, in minor units.
     * @return ?array{payment: Payment, amount: int}
     */
    public function toPaymentMethod(InvoiceLine $line, Person $payer, int $amount): ?array
    {
        if ($amount <= 0) {
            return null;
        }
        $paidLine = $this->paymentsOf($line);
        foreach (Payment::query()->whereIn('id', array_keys($paidLine))->where('payer_person_id', $payer->id)->orderByDesc('id')->get() as $payment) {
            $back = $this->backThrough($payment, min($amount, $this->leftOf($payment)[$paidLine[$payment->id]] ?? 0));
            if ($back <= 0) {
                continue;
            }

            return ['payment' => $payment, 'amount' => $back];
        }

        return null;
    }

    /**
     * How much of an amount can go back to the method that paid a payment (PAY-41): nothing for a payment not
     * taken through a plugin here, one whose charge is disputed, or one whose plugin cannot be asked now;
     * otherwise the amount, never more than the payment still holds, and nothing where that is less than its
     * charge took and the plugin gives back only the whole. Read under the payer's lock to be relied on.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What would go back, in minor units.
     */
    public function backThrough(Payment $payment, int $amount): int
    {
        if ($amount <= 0) {
            return 0;
        }
        $from = $this->sourceOf($payment);
        if ($from instanceof Refusal || $this->disputed($from->charge)) {
            return 0;
        }
        $back = min($amount, $this->stillHolds($payment));
        if ($back <= 0 || ($back < $from->charged->amount && ! $from->plugin->can(PaymentAbility::RefundsInPart))) {
            return 0;
        }

        return $back;
    }

    /**
     * What may be refunded of a payment now, the one figure a refund form offers (PAY-10, PAY-16): what is
     * left of each line it paid and of the credit it left awaiting a decision, added up, and never more than
     * the payment still holds. It is not read under a lock: each step reads it again as it acts.
     *
     * @param  Payment  $payment  The payment.
     * @return int In minor units of the payment's currency.
     */
    public function refundable(Payment $payment): int
    {
        return min($this->stillHolds($payment), array_sum($this->leftOf($payment)) + $this->creditLeftOf($payment));
    }

    /**
     * The payments that paid a line, each with the row key of the line it paid: the line's own, and,
     * where a credit line that gives back part of another line paid it, the payments of that other line,
     * and so on back. A payment met twice keeps the nearest line.
     *
     * @param  InvoiceLine  $line  The line.
     * @return array<int, int> The line's row key, by the payment's row key.
     */
    private function paymentsOf(InvoiceLine $line): array
    {
        $found = [];
        $seen = [];
        $lineKey = $line->id;
        $next = [$lineKey];
        while ($next !== []) {
            $lineKey = array_shift($next);
            if (isset($seen[$lineKey])) {
                continue;
            }
            $seen[$lineKey] = true;
            foreach (PaymentAllocation::query()->where('invoice_line_id', $lineKey)->orderBy('id')->get() as $allocation) {
                if ($allocation->payment_id !== null) {
                    $found[$allocation->payment_id] ??= $lineKey;
                } elseif ($allocation->from_line_id !== null) {
                    $named = InvoiceLine::query()->whereKey($allocation->from_line_id)->value('gives_back_of_line_id');
                    if ($named !== null) {
                        $next[] = (int) $named;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Take the ledger lock of the payment's payer and of every payer of the lines it paid, in the order of
     * their keys ({@see Ledger::lockPayersOf()}), for the transaction: what a confirmation takes before its
     * order's row, and what the check of its `If-Match` takes too (API-26).
     *
     * @param  Payment  $payment  The payment.
     * @return bool False where one of them was merged into another person meanwhile, which a caller answers
     *              as not found.
     *
     * @throws \RuntimeException When another write holds a lock too long.
     */
    public function lockPayersOf(Payment $payment): bool
    {
        $payer = (int) Payment::query()->whereKey($payment->id)->value('payer_person_id');
        $lines = array_values(InvoiceLine::query()->whereIn('id', PaymentAllocation::query()->select('invoice_line_id')->where('payment_id', $payment->id))->orderBy('id')->get()->all());
        try {
            $this->writer->lockPayersOf($lines, [$payer]);
        } catch (PayerNoLongerStands) {
            return false;
        }

        return true;
    }

    /**
     * What may go back of a credit an order names: what is left of it to spend, which leaves out what
     * every refund of it under way holds; or, for the credit the order's own payment left awaiting a decision,
     * what of it still awaits, less what refunds of it under way hold (PAY-24). Read under the payer's lock to
     * be relied on.
     *
     * @param  Payment  $payment  The payment the order gives back through.
     * @param  Credit  $credit  The credit.
     */
    private function namedCreditLeft(Payment $payment, Credit $credit): int
    {
        $payer = Person::query()->whereKey($credit->payer_person_id)->first();
        foreach ($payer === null ? [] : $this->ledger->creditsToSpend($payer) as ['credit' => $spendable, 'left' => $left]) {
            if ($spendable->id === $credit->id) {
                return $left;
            }
        }
        if ($credit->from_payment_id !== $payment->id) {
            return 0;
        }
        foreach ($this->ledger->creditsOf($payment) as ['credit' => $own, 'left' => $left, 'awaiting' => $awaiting]) {
            if ($own->id === $credit->id && $awaiting) {
                return max(0, $left - ($this->holds->getCreditHeldByCredit([$credit->id])[$credit->id] ?? 0) - $this->holds->getCreditHeld($payment));
            }
        }

        return 0;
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

        return $charge !== null && $charge->state === PaymentsChargeState::Succeeded && $charge->provider_reference !== null ? $charge : null;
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
        if (! $this->locks->acquireForTransaction(Ledger::payerLock($payer), self::LOCK_WAIT_SECONDS)) {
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
     * Where a refund of a payment goes back through: the charge here that took it, or, for a payment that
     * the import brought with the payment company's id for its charge, the plugin the setting names for
     * its source, where that plugin refunds a charge made elsewhere.
     *
     * @param  Payment  $payment  The payment.
     * @return RefundSource|Refusal A refusal with code `notRefundableHere` for a payment not taken through
     *                              a plugin here, or `pluginNotOffered` where its plugin cannot be asked now.
     */
    private function sourceOf(Payment $payment): RefundSource|Refusal
    {
        $charge = $this->chargeOf($payment);
        if ($charge !== null) {
            $plugin = $this->offered($charge->plugin_id);

            return $plugin instanceof Refusal ? $plugin : new RefundSource($plugin, $charge->plugin_id, $charge, (string) $charge->provider_reference, new Money($charge->amount, $charge->currency));
        }
        $providerReference = $payment->brought_by_import ? $this->imported->of($payment)?->provider_reference : null;
        $named = $providerReference === null ? null : $this->importedPaymentsPlugin($payment);
        if ($providerReference === null || $named === null || $named->recordId === null || ! $named->can(PaymentAbility::RefundsExternalCharges)) {
            return self::notRefundableHere();
        }
        $plugin = $this->offered($named->recordId);

        return $plugin instanceof Refusal ? $plugin : new RefundSource($plugin, $named->recordId, null, $providerReference, new Money($payment->amount, $payment->currency));
    }

    /**
     * The payment plugin the setting names for the import source that brought a payment, as installed;
     * null where the setting names none, or names one not installed.
     *
     * @param  Payment  $payment  The payment, brought by the import.
     */
    public function importedPaymentsPlugin(Payment $payment): ?InstalledPlugin
    {
        // The reference is the import's key of the payment, which holds its source's id between two fixed parts.
        [$before, $after] = explode("\0", MoneyImport::paymentKey("\0", ''), 2);
        $rest = str_starts_with($payment->reference, $before) ? substr($payment->reference, strlen($before)) : '';
        $end = strpos($rest, $after);
        $sourceId = $end === false ? '' : substr($rest, 0, $end);
        $source = $sourceId === '' ? null : $this->registry->find($sourceId);
        $named = $source === null ? null : ($this->settings->structured(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN)[$source->name()] ?? null);

        return is_string($named) ? $this->registry->find($named) : null;
    }

    /**
     * Whether an order's parts give back the whole of what each line charged, and every line is a term of
     * a membership, so the paid-through day may move back (PAY-10).
     *
     * @param  list<array{0: InvoiceLine, 1: int}>  $parts  Each line with what goes back of it.
     */
    private function givesBackWholeTerms(array $parts): bool
    {
        $figures = $this->ledger->figures(array_map(static fn (array $part): int => $part[0]->id, $parts));
        foreach ($parts as [$line, $back]) {
            if ($line->type !== InvoiceLineType::MembershipTerm || $line->term_starts_on === null || $back !== ($figures[$line->id] ?? null)?->charged()) {
                return false;
            }
        }

        return $parts !== [];
    }

    /**
     * The plugin of a record, as installed, while it can still be asked to give money back.
     *
     * @param  int  $pluginRecordId  The row key of its record.
     * @return InstalledPlugin|Refusal A refusal with code `pluginNotOffered` where it cannot.
     */
    private function offered(int $pluginRecordId): InstalledPlugin|Refusal
    {
        $publicId = PluginRecord::query()->whereKey($pluginRecordId)->value('public_id');
        $installed = is_string($publicId) ? $this->registry->find($publicId) : null;
        $handed = $installed === null ? null : $this->registry->paymentPlugin($installed);
        if ($installed === null || $handed instanceof Refusal) {
            return self::pluginOffRefusal();
        }

        return $installed;
    }

    /**
     * The refusal of a refund whose plugin cannot be asked to give money back now.
     */
    private static function pluginOffRefusal(): Refusal
    {
        return new Refusal(RefusalCode::PluginNotOffered, 'The payment company this payment was charged through cannot be asked to refund it now.', 'A refund goes through the plugin that took the payment, while it is installed and not switched off (PAY-50).');
    }

    /**
     * Whether a charge is disputed so that its payment is not refunded here: a dispute of it whose newest
     * report says it is open or lost (PAY-11). A won one holds nothing back.
     *
     * @param  ?Charge  $charge  The charge; null for a payment with none here, which is disputed at none.
     */
    private function disputed(?Charge $charge): bool
    {
        return $charge !== null && Dispute::query()->where('charge_id', $charge->id)
            ->whereRaw(Disputes::STATUS_SQL.' in (?, ?)', [PaymentDisputeState::Opened->value, PaymentDisputeState::Lost->value])->exists();
    }

    /**
     * Whether a payment is disputed so that it is not refunded here, as {@see order()} refuses it: its charge
     * here has a dispute open or lost (PAY-11). The dispute decides what becomes of its money, so nothing of it
     * is given back as credit either.
     *
     * @param  Payment  $payment  The payment.
     */
    public function isDisputed(Payment $payment): bool
    {
        return $this->disputed($this->chargeOf($payment));
    }

    /**
     * Whether the plugin that would give a payment back is gone for good, as against one that refused for a
     * moment: its record, as an admin last set it, is in a state that hands it no work about the past, which
     * is off (PAY-50), or there is none. A plugin whose record is not off but that could not be asked now, its
     * build faulted, its files not read or not fitting while it is updated, is not gone: the money can still
     * go back to the method that paid. The record decides, not the folder, so a passing fault never reads as
     * a plugin switched off.
     *
     * @param  Payment  $payment  The payment.
     */
    public function pluginIsGone(Payment $payment): bool
    {
        $charge = $this->chargeOf($payment);
        $recordId = $charge !== null ? $charge->plugin_id : $this->importedPaymentsPlugin($payment)?->recordId;
        $record = $recordId === null ? null : PluginRecord::query()->whereKey($recordId)->first();

        return $record === null || $record->state !== PluginState::InUse;
    }

    /**
     * The refusal of a payment whose charge is disputed.
     */
    private static function disputedRefusal(): Refusal
    {
        return new Refusal(RefusalCode::PaymentDisputed, 'This payment is disputed at the payment company, so it is not refunded here. The dispute decides whether the money is refunded.', 'A payment whose charge has a dispute open or lost is not refunded through its plugin (PAY-11).');
    }

    /**
     * The refusal of a payment not taken through a plugin here, for another to give where it asks the same.
     */
    public static function notRefundable(): Refusal
    {
        return self::notRefundableHere();
    }

    /**
     * The refusal of a payment not taken through a plugin here.
     */
    private static function notRefundableHere(): Refusal
    {
        return new Refusal(RefusalCode::NotRefundableHere, 'This payment was not charged through this system, so it is refunded where it was made.', 'Only a payment a plugin took here through a charge that succeeded, or one the import brought with its payment company\'s id and a plugin here that refunds a charge made elsewhere, is refunded through a plugin (PAY-50).');
    }

    /**
     * The refusal of a refund larger than what is left.
     */
    private static function tooLarge(): Refusal
    {
        return new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', 'What may go back of a line is what the payment paid of it, less what refunds, voids and refunds under way gave back or hold.');
    }
}
