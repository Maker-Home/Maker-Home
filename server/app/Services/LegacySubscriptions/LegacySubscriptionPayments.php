<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\MembershipDueItems;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Records a payment a payment company reports it took for a subscription it runs itself (docs/design.md
 * PAY-55, PAY-56, PAY-57, PAY-59, MIG-14): against the member it is found for, as received, on the payment
 * company's own day, or held whole where it matches nobody.
 *
 * A payment of an active subscription pays the oldest line of its membership's terms raised here that is
 * unpaid. Where none is, the membership's next term is invoiced first, from the day after its last day paid
 * for, at the price its plan is quoted at, telling nobody, since the payment is recorded with it. The
 * payment is recorded by {@see Ledger::recordPayment()}, so a line it pays in full moves the paid-through
 * day. Less than the line owes: where the setting honors the old rate, the difference is waived first, and
 * otherwise it stays owed. More: the rest is credit. A receipt is sent where its setting says.
 *
 * A payment of a subscription that ended, or a second one of a membership another
 * still pays for, is recorded by {@see Ledger::recordAwaitingDecision()}: a credit in the treasurer's queue,
 * since a membership has one biller. So is one whose membership has no term to invoice, since a payment
 * received is never dropped. A payment that matches nobody, several people, or no membership in force, or
 * that is in another currency than the organization's, is held whole, an item of the same queue.
 *
 * While the import source still bills the membership, nothing is recorded here: the report stays in the
 * subscription's history, and a shadow row says what it would have recorded (MIG-37). Every write happens
 * in the transaction of the call that carried it.
 */
final readonly class LegacySubscriptionPayments
{
    /** Why an amount is waived where the old rate is honored. */
    private const string OLD_RATE = 'The amount a subscription at the payment company has long taken is honored for this term.';

    /**
     * @param  LegacySubscriptions  $subscriptions  Finds and links the subscription.
     * @param  MembershipDueItems  $dueItems  The membership's payer and its next term.
     * @param  PriceQuotes  $quotes  Prices that term.
     * @param  Ledger  $ledger  Records the payment.
     * @param  LedgerReader  $reader  The lines still owed, and the organization's currency.
     * @param  MembershipDays  $days  The payment company's day of a moment.
     * @param  SettingsReader  $settings  Whether an old rate is honored, and whether a receipt is sent.
     * @param  LegacyShadowRows  $shadow  What a payment would have recorded while the import source bills.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LegacySubscriptions $subscriptions,
        private MembershipDueItems $dueItems,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $reader,
        private MembershipDays $days,
        private SettingsReader $settings,
        private LegacyShadowRows $shadow,
        private LoggerInterface $log,
    ) {}

    /**
     * The ledger's reference for a payment a plugin's company took for a subscription: one payment, one
     * reference, so the same payment recorded again moves no money twice.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $paymentReference  The payment company's own id for the payment.
     */
    public static function reference(InstalledPlugin $plugin, string $paymentReference): string
    {
        return 'subscription:'.$plugin->id->value.':'.$paymentReference;
    }

    /**
     * Record a payment received, once its report is kept. Must be called inside a transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call reported it, with a record.
     * @param  SubscriptionReport  $report  The report of the payment.
     * @param  string  $reportId  The public id of the report as it is kept in the subscription's history.
     * @return true|Refusal A refusal with code `unavailable` where the payer was merged into another person
     *                      while it was recorded: the call is tried again.
     *
     * @throws \LogicException When the plugin has no record, or the report is not of a payment with an amount.
     */
    public function received(InstalledPlugin $plugin, SubscriptionReport $report, string $reportId): true|Refusal
    {
        if ($plugin->recordId === null || $report->paymentReference === null || $report->amount === null || $report->amount->amount <= 0) {
            throw new \LogicException('A payment received is recorded from a plugin on record, with its id and an amount above nothing.');
        }
        $subscription = $this->subscriptions->byReference($plugin->recordId, $report->subscriptionKey)
            ?? $this->subscriptions->linkByEmail($plugin->recordId, $report->subscriptionKey, $report->payerAddress);
        if ($subscription instanceof HeldPaymentReason) {
            return $this->held($plugin, $report, $subscription);
        }
        $membership = $this->subscriptions->membershipInForce($subscription);
        if ($membership === null) {
            return $this->held($plugin, $report, HeldPaymentReason::NoMembershipInForce);
        }
        if ($report->amount->currency !== $this->reader->currency()) {
            return $this->held($plugin, $report, HeldPaymentReason::OtherCurrency);
        }
        if ($membership->billed_by !== MembershipBiller::Here) {
            $this->shadow->write($subscription, LegacyShadowRowType::PaymentRecorded, $this->days->dayOf($report->at), $report->amount, $reportId);
            $this->log->info('A legacy subscription\'s payment is kept in its history with a shadow row alone while the import source bills its membership', ['legacySubscriptionId' => $subscription->public_id, 'membershipId' => $membership->public_id]);

            return true;
        }
        $payment = $this->recordMatched($plugin, $report, $subscription, $membership);

        return $payment instanceof Refusal ? $payment : true;
    }

    /**
     * Record a payment of a subscription matched to a membership billed here and in force, in the
     * organization's currency: against the membership's term line, or as a credit awaiting a decision where
     * the subscription no longer bills it. The payment a matched report records and the payment a held one
     * an admin assigns both go this way, once, since the ledger's reference names the payment. Must be
     * called inside a transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose company took it, with a record.
     * @param  SubscriptionReport  $report  The report of the payment, with its id and amount.
     * @param  LegacySubscription  $subscription  The subscription it pays.
     * @param  Membership  $membership  Its membership.
     * @return Payment|Refusal The payment recorded. A refusal with code `unavailable` where the payer was
     *                         merged into another person while it was recorded: it is tried again.
     */
    public function recordMatched(InstalledPlugin $plugin, SubscriptionReport $report, LegacySubscription $subscription, Membership $membership): Payment|Refusal
    {
        $payer = $this->dueItems->payerOf($membership);
        if ($subscription->status() !== LegacySubscriptionStatus::Active || $this->subscriptions->isSecond($subscription)) {
            return $this->awaitingDecision($plugin, $report, $payer, $subscription, 'The membership is not billed by this subscription.');
        }
        $line = $this->termLine($membership, $payer, $subscription, $this->days->dayOf($report->at));
        if ($line === null) {
            return $this->awaitingDecision($plugin, $report, $payer, $subscription, 'The membership has no term to pay.');
        }
        $amount = $report->amount ?? throw new \LogicException('A payment received names its amount.');
        $this->honorOldRate($line, $amount);
        $payment = $this->ledger->recordPayment($this->newPayment($plugin, $report, $payer, [$line]));
        if ($payment instanceof Refusal) {
            return $this->refused($payment);
        }
        $this->log->info('A legacy subscription\'s payment was recorded', ['legacySubscriptionId' => $subscription->public_id, 'paymentId' => $payment->public_id, 'lineId' => $line->public_id]);

        return $payment;
    }

    /**
     * The line of the membership's terms a payment of its subscription pays, or that is not paid when one
     * fails: the oldest raised here that is still owed on, or else the next term, invoiced now, telling
     * nobody, once for each term; null where it has no next term or that term cannot be priced or raised,
     * each logged. Must be called inside a transaction.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Who pays for it.
     * @param  LegacySubscription  $subscription  The subscription that pays.
     * @param  string  $day  The day the term is priced and invoiced on, `Y-m-d`.
     */
    public function termLine(Membership $membership, Person $payer, LegacySubscription $subscription, string $day): ?InvoiceLine
    {
        $open = $this->reader->openLinesFor(InvoiceLineType::MembershipTerm, $membership->public_id);
        $raisedHere = $open === [] ? [] : Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $open))->where('brought_by_import', false)->pluck('id')->all();
        foreach ($open as $line) {
            if (in_array($line->invoice_id, $raisedHere, true)) {
                return $line;
            }
        }
        $item = $this->dueItems->nextTermOfHeld($membership);
        if ($item === null || $item->term === null) {
            $this->log->warning('A legacy subscription\'s membership has no next term to invoice', ['legacySubscriptionId' => $subscription->public_id, 'membershipId' => $membership->public_id]);

            return null;
        }
        $priced = $this->quotes->quote(new PriceRequest([$item], $day, $payer->public_id));
        if ($priced instanceof Refusal) {
            $this->log->warning('A legacy subscription\'s next term could not be priced', ['legacySubscriptionId' => $subscription->public_id, 'code' => $priced->code->value]);

            return null;
        }
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, $priced, $day, originKey: 'legacySubscription:'.$subscription->public_id.':'.$item->term->startsOn, chargeOrdered: true));
        if ($invoice instanceof Refusal) {
            $this->log->warning('A legacy subscription\'s next term could not be invoiced', ['legacySubscriptionId' => $subscription->public_id, 'code' => $invoice->code->value]);

            return null;
        }
        foreach ($this->reader->linesOf($invoice) as $line) {
            if ($line->type === InvoiceLineType::MembershipTerm && $line->for_record === $membership->public_id && $this->reader->figures([$line->id])[$line->id]->owed() > 0) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Waive what a payment leaves owed of a line, where the setting honors an old rate (PAY-57).
     *
     * @param  InvoiceLine  $line  The line it pays.
     * @param  Money  $amount  What was received.
     */
    private function honorOldRate(InvoiceLine $line, Money $amount): void
    {
        $owed = $this->reader->figures([$line->id])[$line->id]->owed();
        if ($amount->amount >= $owed || ! $this->settings->boolean(LegacySubscriptionSettings::HONORS_OLD_RATE)) {
            return;
        }
        $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
        $waived = $this->ledger->adjust($invoice, $line, LedgerAdjustmentType::Waive, $owed - $amount->amount, self::OLD_RATE, ActedBy::system());
        if ($waived instanceof Refusal) {
            $this->log->warning('An old rate could not be honored, so the difference stays owed', ['lineId' => $line->public_id, 'code' => $waived->code->value]);
        }
    }

    /**
     * Record the payment as a credit awaiting the treasurer's decision.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  SubscriptionReport  $report  The report of the payment.
     * @param  Person  $payer  Who pays for the membership.
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  string  $why  Why, for the log.
     */
    private function awaitingDecision(InstalledPlugin $plugin, SubscriptionReport $report, Person $payer, LegacySubscription $subscription, string $why): Payment|Refusal
    {
        $payment = $this->ledger->recordAwaitingDecision($this->newPayment($plugin, $report, $payer, []));
        if ($payment instanceof Refusal) {
            return $this->refused($payment);
        }
        $this->log->info('A legacy subscription\'s payment awaits a decision', ['legacySubscriptionId' => $subscription->public_id, 'paymentId' => $payment->public_id, 'why' => $why]);

        return $payment;
    }

    /**
     * Hold a payment whole, once.
     *
     * @param  InstalledPlugin  $plugin  The plugin, with a record.
     * @param  SubscriptionReport  $report  The report of the payment, with its id and amount.
     * @param  HeldPaymentReason  $reason  Why.
     */
    private function held(InstalledPlugin $plugin, SubscriptionReport $report, HeldPaymentReason $reason): true
    {
        $existing = HeldPayment::query()->where('plugin_id', $plugin->recordId)->where('payment_reference', $report->paymentReference)->lockForUpdate()->first();
        if ($existing !== null) {
            return true;
        }
        $held = new HeldPayment([
            'plugin_id' => $plugin->recordId,
            'subscription_reference' => $report->subscriptionKey,
            'payment_reference' => $report->paymentReference,
            'amount' => $report->amount?->amount,
            'currency' => $report->amount?->currency,
            'received_at' => $report->at,
            'payer_email' => $report->payerAddress,
            'reason' => $reason,
            'assigned_membership_id' => null,
            'assigned_payment_id' => null,
            'given_back_at' => null,
        ]);
        $held->save();
        $this->log->info('A legacy subscription\'s payment is held for the treasurer', ['heldPaymentId' => $held->public_id, 'reason' => $reason->value]);

        return true;
    }

    /**
     * The payment to record.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  SubscriptionReport  $report  The report of the payment, with its id and amount.
     * @param  Person  $payer  Who pays.
     * @param  list<InvoiceLine>  $lines  The lines it pays.
     */
    private function newPayment(InstalledPlugin $plugin, SubscriptionReport $report, Person $payer, array $lines): NewPayment
    {
        $amount = $report->amount ?? throw new \LogicException('A payment received names its amount.');

        return new NewPayment(
            $payer,
            $amount,
            LedgerPaymentMethod::Plugin,
            self::reference($plugin, (string) $report->paymentReference),
            $this->days->dayOf($report->at),
            $lines,
            pluginId: $plugin->id->value,
            receipt: $this->settings->boolean(LegacySubscriptionSettings::SENDS_RECEIPT),
        );
    }

    /**
     * The answer to the ledger's refusal: a payer merged into another while the payment was recorded is
     * tried again, when the merge has finished; anything else the ledger refuses is a defect.
     *
     * @param  Refusal  $refusal  The ledger's refusal.
     *
     * @throws \LogicException For any refusal but a payer merged away.
     */
    private function refused(Refusal $refusal): Refusal
    {
        if ($refusal->code !== RefusalCode::NotFound) {
            throw new \LogicException("The ledger refused a legacy subscription's payment: {$refusal->code->value}.");
        }

        return new Refusal(RefusalCode::Unavailable, 'This payment cannot be recorded now. It is tried again.', 'Its payer was merged into another person while it was recorded.');
    }
}
