<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PluginWork;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\StuckAge;
use App\Support\ActedBy;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Carries a refund out (docs/design.md PAY-10, PAY-16, PAY-50; decision 20 of the plan): the worker's half
 * of what {@see RefundOrders} confirmed, and the one place a refund's outcome is recorded. It holds the
 * order's named lock for the whole of its work, so the job, a repeat of it and an admin settling it by hand
 * never work one refund at once, and calls the plugin that took the payment outside any transaction, under
 * the order's own id as the reference and a key made from it, after committing `sending` in a short
 * transaction of its own.
 *
 * The payment contract has no read of a refund, so a refund whose outcome is not known stays in `sending`
 * and is sent again under the same key once the setting's time has passed, which the payment company
 * answers as it then stands: it is never recorded failed by a guess and never becomes a second refund. One
 * pending is sent again the same way until it settles. A refusal with `unavailable` says nothing was done
 * and leaves it as it is, to be sent again; any other, of a refund the company never took, is a refund that
 * can never be made, recorded as failed. A refund that succeeded is recorded on the ledger under the
 * order's id, by the admin who ordered it, split between each line's price and taxes, and what it takes of
 * the payment's credit, so a refund recorded twice gives back once; money that went back is always
 * recorded, whole ({@see Ledger::refundAsMade()}), and an order reads succeeded only with its row on the
 * ledger: one that could not be written leaves the order as it was, logged at error. It moves no paid-through day itself: an order whose admin answered that the
 * day moves back is read as such by {@see RefundedTerms} once it succeeded. A refund sent or pending past the payments part's
 * age for a stuck charge since it was first sent is stuck: the settling job reports it at error on each run, and an admin settles it
 * by hand ({@see settleByHand()}) from what the payment company's own records show.
 */
final readonly class RefundWorker
{
    /** How long the worker waits for another holder of a refund's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** The detail of a refund an admin settled by hand. */
    public const string BY_HAND_DETAIL = 'settledByHand';

    /**
     * @param  ConnectionResolverInterface  $connections  The two short transactions. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each refund's lock.
     * @param  PluginRegistry  $registry  Hands out the plugin, guarded.
     * @param  RefundOrders  $orders  The orders and the payer's lock.
     * @param  Ledger  $ledger  Records a refund that succeeded.
     * @param  SettingsReader  $settings  When a refund sent is sent again, and when it is stuck.
     * @param  MembershipDays  $days  The day money went back on.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  StuckAge  $stuck  Whether a refund is stuck.
     * @param  AutomaticRefunds  $atOnce  Which orders were made at once, and what follows when one fails.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PluginRegistry $registry,
        private RefundOrders $orders,
        private Ledger $ledger,
        private SettingsReader $settings,
        private MembershipDays $days,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private StuckAge $stuck,
        private AutomaticRefunds $atOnce,
    ) {}

    /**
     * The name of a refund's lock.
     *
     * @param  string  $refundOrderId  The order's public id.
     */
    public static function lockOf(string $refundOrderId): string
    {
        return 'paymentReports.refund.'.$refundOrderId;
    }

    /**
     * Work one refund as far as it goes now: send one confirmed, send again one sent long enough ago or
     * pending, leave one settled or waiting for its confirmation. Called outside any transaction.
     *
     * @param  string  $refundOrderId  The order's public id.
     *
     * @throws \LogicException Inside a transaction, which would hold a plugin's call.
     */
    public function carryOut(string $refundOrderId): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A refund is carried out outside any transaction.');
        }
        $lock = self::lockOf($refundOrderId);
        if (! $this->locks->takeForSession($lock, self::LOCK_WAIT_SECONDS)) {
            $this->log->info('A refund is being worked elsewhere', ['refundOrderId' => $refundOrderId]);

            return;
        }
        try {
            $order = $this->orders->find($refundOrderId);
            if ($order === null || ! $order->state->isUnderWay()) {
                return;
            }
            if ($order->state === PaymentReportsRefundState::Sending && ! $this->sentLongAgo($order)) {
                $this->log->info('A refund sent only now is left to the call that sent it', ['refundOrderId' => $refundOrderId]);

                return;
            }
            $this->send($order);
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Whether a refund is stuck: sent or pending, and first sent longer ago than the payments part's age
     * for a stuck charge, so an admin is alerted and may settle it by hand. Sending it again never makes
     * it younger (PAY-16).
     *
     * @param  RefundOrder  $order  The order.
     */
    public function isStuck(RefundOrder $order): bool
    {
        return $this->stuck->refund($order);
    }

    /**
     * Take the lock the worker works a refund under, for the open transaction, as settling it by hand takes it
     * first: what the check of that write's `If-Match` takes first too (docs/design.md API-26).
     *
     * @param  RefundOrder  $order  The refund.
     * @return bool Whether it was taken; false while the worker holds it past the wait.
     */
    public function lockToSettle(RefundOrder $order): bool
    {
        return $this->locks->takeForTransaction(self::lockOf($order->public_id), self::LOCK_WAIT_SECONDS);
    }

    /**
     * Settle a stuck refund by hand, as an admin states the payment company's own records show it: given
     * back, with the company's id for the refund and the day, is recorded exactly as the worker records a
     * refund that succeeded; not given back is recorded as failed, which frees what it held of the payment.
     * A refund settled already that a report of the company contradicts is settled too, and what the report
     * said is cleared: given back, for one that failed, is recorded as the worker records one that
     * succeeded. Not given back, for one that succeeded, leaves the refund on the ledger as it is, since the
     * ledger has no row that takes a refund back, and is logged. Called in the operation's transaction,
     * under the acting admin.
     *
     * @param  RefundOrder  $order  The order.
     * @param  ?string  $companyReference  The company's own id for the refund; null for one not given back.
     * @param  ?string  $givenBackOn  The day it went back, `Y-m-d`; null for one not given back.
     * @return RefundOrder|Refusal The order as it now stands. A refusal with code `refundNotStuck` for one
     *                             not sent or pending past the age and that no report contradicts, or that
     *                             the worker is working now.
     *
     * @throws \LogicException Outside a transaction, or for a reference given without its day.
     */
    public function settleByHand(RefundOrder $order, ?string $companyReference, ?string $givenBackOn): RefundOrder|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A refund is settled by hand inside the operation\'s transaction.');
        }
        if (($companyReference === null) !== ($givenBackOn === null)) {
            throw new \LogicException('A refund given back is settled with its company\'s reference and its day, and one not given back with neither.');
        }
        $notStuck = new Refusal(RefusalCode::RefundNotStuck, 'This refund is still being settled, and is not settled manually.', 'Only a refund sent or pending for longer than '.PaymentsSettings::STUCK_AFTER_SECONDS.' is settled by hand, and not while the worker holds it (PAY-16).');
        if (! $this->lockToSettle($order)) {
            return $notStuck;
        }
        $this->lockPayer($order);
        $fresh = $this->fresh($order);
        if ($fresh->reported_outcome !== null && in_array($fresh->state, [PaymentReportsRefundState::Succeeded, PaymentReportsRefundState::Failed], true)) {
            if ($companyReference !== null && $givenBackOn !== null && $fresh->state === PaymentReportsRefundState::Failed) {
                $this->succeeded($fresh, $companyReference, $givenBackOn, self::BY_HAND_DETAIL);
                $fresh = $this->fresh($fresh);
            } elseif ($companyReference === null && $fresh->state === PaymentReportsRefundState::Succeeded) {
                $this->log->warning('A refund recorded as given back was settled by hand as not given back; the ledger keeps its refund', ['refundOrderId' => $fresh->public_id]);
            }
            $fresh->fill(['reported_outcome' => null, 'reported_at' => null]);
            $fresh->save();

            return $this->fresh($fresh);
        }
        if (! $this->isStuck($fresh)) {
            return $notStuck;
        }
        if ($companyReference !== null && $givenBackOn !== null) {
            $this->succeeded($fresh, $companyReference, $givenBackOn, self::BY_HAND_DETAIL);
        } else {
            $this->failed($fresh, PaymentFailureReason::CompanyFault, self::BY_HAND_DETAIL);
        }

        return $this->fresh($fresh);
    }

    /**
     * Send a refund: commit `sending` for one confirmed and not sent, and ask the plugin, under the same
     * key each time.
     *
     * @param  RefundOrder  $order  The order, under way.
     */
    private function send(RefundOrder $order): void
    {
        $payments = $this->plugin($order);
        if ($payments === null) {
            return;
        }
        $sending = $this->connections->connection()->transaction(function () use ($order): bool {
            $fresh = $this->fresh($order);
            if (! $fresh->state->isUnderWay()) {
                return false;
            }
            $fresh->fill([
                'state' => $fresh->state === PaymentReportsRefundState::Ordered ? PaymentReportsRefundState::Sending : $fresh->state,
                'sent_at' => $this->clock->now(),
                'first_sent_at' => $fresh->first_sent_at ?? $this->clock->now(),
            ]);
            $fresh->save();

            return true;
        });
        if ($sending) {
            $this->record($order, $payments->refund($this->request($order)));
        }
    }

    /**
     * Record what the plugin answered.
     *
     * @param  RefundOrder  $order  The order.
     * @param  PaymentRefund|PaymentOutcomeUnknown|Refusal  $answer  What it answered.
     */
    private function record(RefundOrder $order, PaymentRefund|PaymentOutcomeUnknown|Refusal $answer): void
    {
        if ($answer instanceof PaymentOutcomeUnknown) {
            $this->log->warning('A refund\'s outcome is not known, and it is sent again later under the same key', ['refundOrderId' => $order->public_id, 'action' => $answer->action]);

            return;
        }
        $this->connections->connection()->transaction(function () use ($order, $answer): void {
            $this->lockPayer($order);
            $fresh = $this->fresh($order);
            if (! $fresh->state->isUnderWay()) {
                return;
            }
            if ($answer instanceof Refusal) {
                $this->refused($fresh, $answer);

                return;
            }
            match ($answer->outcome) {
                PaymentOutcome::Succeeded => $this->succeeded($fresh, (string) $answer->companyReference, $this->days->dayOf($answer->at), null),
                PaymentOutcome::Pending => $this->pending($fresh, $answer),
                PaymentOutcome::Failed => $this->failed($fresh, $answer->failureReason ?? PaymentFailureReason::CompanyFault, null),
            };
        });
    }

    /**
     * A refusal: nothing was done. One the plugin may take later leaves the refund to be sent again; any
     * other, of a refund the company never took, can never be made. One the company holds as pending is
     * never failed by a refusal of a repeat: it is left, at error, for an admin.
     *
     * @param  RefundOrder  $order  The order, locked.
     * @param  Refusal  $refusal  The refusal.
     */
    private function refused(RefundOrder $order, Refusal $refusal): void
    {
        $context = ['refundOrderId' => $order->public_id, 'code' => $refusal->code->value];
        if ($refusal->code === RefusalCode::Unavailable) {
            $this->log->warning('A refund was not taken now, and is sent again later', $context);

            return;
        }
        if ($order->state === PaymentReportsRefundState::Pending) {
            $this->log->error('A pending refund was refused when it was sent again, and waits for an admin', $context);

            return;
        }
        $this->failed($order, PaymentFailureReason::NeverWorks, $refusal->code->value);
    }

    /**
     * A refund that succeeded: on the ledger under the order's id, by the admin who ordered it, or by nobody
     * for a refund the system ordered itself, taking first
     * the credit the order names, where it names one. A refund made at once takes the payment's credit
     * awaiting a decision first, never a line the payment paid, and tells the payer nothing more, since
     * `payment.unapplied` told them ({@see AutomaticRefunds::isAtOnce()}).
     *
     * @param  RefundOrder  $order  The order, locked.
     * @param  string  $companyReference  The company's own id for it.
     * @param  string  $day  The day it went back, `Y-m-d`.
     * @param  ?string  $detail  How it was settled, for an admin; null for an answer of the plugin.
     */
    private function succeeded(RefundOrder $order, string $companyReference, string $day, ?string $detail): void
    {
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();
        $ordered = $this->orders->linesOf($order);
        $lines = InvoiceLine::query()->whereIn('id', array_map(static fn (RefundOrderLine $line): int => $line->invoice_line_id, $ordered))->get()->keyBy('id');
        $parts = [];
        foreach ($ordered as $line) {
            $invoiceLine = $lines->get($line->invoice_line_id);
            if ($invoiceLine instanceof InvoiceLine) {
                $parts[] = new RefundPart($invoiceLine, $line->amount);
            }
        }
        $madeBy = $this->orderedBy($order);
        $credit = $order->credit_id === null ? null : Credit::query()->whereKey($order->credit_id)->first();
        $atOnce = AutomaticRefunds::isAtOnce($order);
        try {
            $recorded = $this->ledger->refundAsMade($payment, $order->public_id, $order->reason, $order->amount, $parts, by: $madeBy, creditFirst: $atOnce || ($credit === null && $order->credit_amount > 0), credit: $credit, creditUpTo: $order->credit_amount, tell: ! $atOnce);
        } catch (\Throwable $thrown) {
            $recorded = $thrown;
        }
        if (! $recorded instanceof Refund) {
            // The money went back and is not yet on the ledger: the order stays as it was, to be recorded
            // when it is worked again or settled by hand, and never reads succeeded without its row.
            $this->log->error('A refund went back at its payment company and could not be recorded on the ledger; it stays as it was and waits for an admin', ['refundOrderId' => $order->public_id, 'failure' => $recorded instanceof Refusal ? $recorded->code->value : $recorded->getMessage()]);

            return;
        }
        // A refund failed before and reported gone back after all keeps no reason it failed.
        $order->fill(['state' => PaymentReportsRefundState::Succeeded, 'failure_reason' => null, 'company_reference' => $companyReference, 'given_back_on' => $day, 'detail' => $detail, 'settled_at' => $this->clock->now()]);
        $order->save();
        $this->log->info('Refund succeeded', ['refundOrderId' => $order->public_id]);
    }

    /**
     * A refund the plugin took and has not settled.
     *
     * @param  RefundOrder  $order  The order, locked.
     * @param  PaymentRefund  $answer  What the plugin answered.
     */
    private function pending(RefundOrder $order, PaymentRefund $answer): void
    {
        $order->fill(['state' => PaymentReportsRefundState::Pending, 'company_reference' => $answer->companyReference ?? $order->company_reference]);
        $order->save();
        $this->log->info('Refund pending at its payment company', ['refundOrderId' => $order->public_id]);
    }

    /**
     * A refund that failed: nothing went back, and what it held of the payment is free. Of a refund made at
     * once, the payer is told where the credit awaits a decision again ({@see AutomaticRefunds::failed()}).
     * Of an order whose money becomes credit where it fails, as a person's own cancel of a registration
     * orders it (EVT-7), what it would have given back of each line becomes credit the payer can spend, in the
     * same transaction ({@see creditFailed()}).
     *
     * @param  RefundOrder  $order  The order, locked.
     * @param  PaymentFailureReason  $reason  Why.
     * @param  ?string  $detail  The refusal's code, or how it was settled.
     */
    private function failed(RefundOrder $order, PaymentFailureReason $reason, ?string $detail): void
    {
        $order->fill(['state' => PaymentReportsRefundState::Failed, 'failure_reason' => $reason, 'detail' => $detail, 'settled_at' => $this->clock->now()]);
        $order->save();
        $this->log->warning('Refund failed', ['refundOrderId' => $order->public_id, 'reason' => $reason->value]);
        if (AutomaticRefunds::isAtOnce($order)) {
            $this->atOnce->failed($order);
        }
        if ($order->getAttribute('credit_on_failure') === true) {
            $this->creditFailed($order);
        }
    }

    /**
     * Give each line a failed order named what it would have given back of it as credit the payer can spend,
     * from the order's payment ({@see Ledger::creditBack()}), at most what that payment has left of the line
     * now ({@see RefundOrders::leftOf()}), so what anything else gave back meanwhile is not given again. A
     * payment whose charge is disputed is left to the dispute, which decides whether its money goes back
     * (PAY-11), and logged. A credit the ledger refuses is logged at error, and the rest go on.
     *
     * @param  RefundOrder  $order  The order, failed, locked, under its payer's lock.
     */
    private function creditFailed(RefundOrder $order): void
    {
        $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();
        if ($this->orders->isDisputed($payment)) {
            $this->log->warning('A refund that would have become credit failed, and its payment is disputed, so the dispute decides its money', ['refundOrderId' => $order->public_id]);

            return;
        }
        $left = $this->orders->leftOf($payment);
        $ordered = $this->orders->linesOf($order);
        $lines = InvoiceLine::query()->whereIn('id', array_map(static fn (RefundOrderLine $line): int => $line->invoice_line_id, $ordered))->get()->keyBy('id');
        foreach ($ordered as $orderLine) {
            $line = $lines->get($orderLine->invoice_line_id);
            $amount = min($orderLine->amount, $left[$orderLine->invoice_line_id] ?? 0);
            if (! $line instanceof InvoiceLine || $amount <= 0) {
                continue;
            }
            $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
            $credited = $this->ledger->creditBack($invoice, $line, $amount, $payment, mb_substr("Credit from a refund that failed: {$line->words}", 0, 500), ActedBy::system());
            if ($credited instanceof Refusal) {
                $this->log->error('A refund that failed could not be given back as credit', ['refundOrderId' => $order->public_id, 'invoiceLineId' => $line->public_id, 'code' => $credited->code->value]);
            }
        }
        $this->log->info('A refund that failed was given back as credit', ['refundOrderId' => $order->public_id]);
    }

    /**
     * What the plugin is asked: the refund under the order's own id, and the key made from it. Of a
     * payment that the import brought, the charge is the one the payment company made before this system,
     * named by the company's id the order keeps, and what it took is the payment.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function request(RefundOrder $order): PaymentRefundRequest
    {
        if ($order->charge_id === null) {
            $payment = Payment::query()->whereKey($order->payment_id)->firstOrFail();

            return new PaymentRefundRequest($order->public_id, 'refund:'.$order->public_id, $payment->public_id, (string) $order->charge_company_reference, new Money($order->amount, $order->currency), new Money($payment->amount, $payment->currency), chargeMadeElsewhere: true);
        }
        $charge = Charge::query()->whereKey($order->charge_id)->firstOrFail();

        return new PaymentRefundRequest($order->public_id, 'refund:'.$order->public_id, $charge->public_id, (string) $charge->company_reference, new Money($order->amount, $order->currency), new Money($charge->amount, $charge->currency));
    }

    /**
     * The plugin that took the payment, guarded, for work about the past; null where it is not handed out
     * now, which leaves the refund as it is.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function plugin(RefundOrder $order): ?GuardedPaymentPlugin
    {
        $publicId = PluginRecord::query()->whereKey($order->plugin_id)->value('public_id');
        $installed = is_string($publicId) ? $this->registry->find($publicId) : null;
        $handed = $installed === null ? null : $this->registry->paymentPlugin($installed, PluginWork::Past);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->log->warning('A refund\'s plugin is not handed out now, and the refund waits', ['refundOrderId' => $order->public_id, 'state' => $order->state->value]);

            return null;
        }

        return $handed;
    }

    /**
     * Take the payer's ledger lock for the transaction.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function lockPayer(RefundOrder $order): void
    {
        $this->orders->lockPayer(Payment::query()->whereKey($order->payment_id)->firstOrFail());
    }

    /**
     * Who ordered a refund, and so made the refund it records: the admin, the integration key that called
     * alone (API-22), or the system for an order it made itself. Before the migration that keeps the key, an
     * order names no key.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function orderedBy(RefundOrder $order): ActedBy
    {
        $keyKey = $order->ordered_by_integration_key_id;
        if ($keyKey !== null) {
            return ActedBy::key(IntegrationKey::query()->whereKey($keyKey)->firstOrFail());
        }

        return ActedBy::personOrSystem($order->ordered_by_person_id === null ? null : Person::query()->whereKey($order->ordered_by_person_id)->first());
    }

    /**
     * The order as it stands now, locked for the transaction.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function fresh(RefundOrder $order): RefundOrder
    {
        return RefundOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether a refund in sending was last sent longer ago than the setting, so the call that sent it is
     * over and it may be sent again.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function sentLongAgo(RefundOrder $order): bool
    {
        $after = $this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS);

        return $order->sent_at === null || $order->sent_at->addSeconds($after) < CarbonImmutable::instance($this->clock->now());
    }
}
