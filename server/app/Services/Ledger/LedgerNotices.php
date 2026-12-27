<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerReferences;
use App\Support\Memberships\Money;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The ledger's five notices to a payer (PAY-13, PAY-19, PAY-24, PAY-32, MSG-2, MIG-27), each
 * sent by a job the ledger pushes in the transaction that wrote its row, so a change rolled back tells
 * nobody: a payment received, with the receipt's reference and what the part that owns each line it paid
 * says about it ({@see ReceiptSentences}); an invoice its payer's credit paid in full with
 * no payment, as a purchase their credit covers is, the same receipt saying it was paid with their credit,
 * with the invoice's reference; an invoice raised here and not paid in that transaction,
 * with its reference and the way to pay; a refund made; and a payment of which some could be applied to
 * nothing, with why and what becomes of the rest. Each is in the Billing group, so none may be switched
 * off and each goes on every channel the payer has, whatever they chose, told as {@see PersonOfHook} tells
 * a person: by email at the address they sign in with as well, where their messages go to another (NTF-3,
 * NTF-9). None is sent for a row an import brought.
 *
 * The invoice's notice checks its reason when it is sent: an invoice paid by then, in the transaction that
 * raised it or since, tells nothing. The notice of a payment not applied works out what becomes of the rest
 * when it is sent (P6): being refunded, where the system's own refund of that credit is under way or went
 * back, and held as credit otherwise. The notifier sends nothing twice for one record, so a job tried again
 * tells nobody twice; the notice of a payment not applied is sent once for each of its two outcomes.
 */
final readonly class LedgerNotices
{
    /** An invoice raised and not paid at once. */
    public const string INVOICE_RAISED = 'invoice.raised';

    /** A payment received. */
    public const string PAYMENT_RECEIVED = 'payment.received';

    /** An invoice the payer's credit paid in full, with no payment. */
    public const string PAID_WITH_CREDIT = 'invoice.paidWithCredit';

    /** A refund made. */
    public const string REFUND_MADE = 'refund.made';

    /** A payment of which some could be applied to nothing. */
    public const string PAYMENT_UNAPPLIED = 'payment.unapplied';

    /** The name of the value that holds what the receipt of a payment says about the lines it paid. */
    public const string NOTES = 'notes';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'reference' => 'K7MZX2NV', 'amount' => '$25.00', 'dueOn' => 'the day it is due', 'payAt' => 'the portal\'s address',
        self::NOTES => 'You can stop it at any time by signing in.',
        'reason' => 'Class seat was already paid or is no longer owed.', 'outcome' => '$25.00 is held as credit until an admin decides whether to refund it or let you spend it.'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  LedgerReader  $reader  What an invoice still owes.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  RefundsUnderWay  $underWay  Whether the system's refund of a payment's credit is under way.
     * @param  ReceiptSentences  $sentences  What a payment's receipt says about each type of line it paid.
     * @param  PersonOfHook  $person  Tells the payer at each of their addresses.
     */
    public function __construct(
        private Notifier $notifier,
        private LedgerReader $reader,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private RefundsUnderWay $underWay,
        private ReceiptSentences $sentences,
        private PersonOfHook $person,
    ) {}

    /**
     * The five, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::INVOICE_RAISED, 'An invoice from {organization}',
                'Hello {name}. {organization} has created invoice {reference} for {amount}, due on {dueOn}. You can pay it at {payAt}.'),
            self::entry(self::PAYMENT_RECEIVED, 'Your payment to {organization}',
                'Hello {name}. {organization} has received your payment of {amount}, receipt {reference}. Thank you. {notes}', [self::NOTES]),
            self::entry(self::PAID_WITH_CREDIT, 'Your payment to {organization}',
                'Hello {name}. {organization} has received your payment of {amount}, paid with your credit, receipt {reference}. Thank you.'),
            self::entry(self::REFUND_MADE, 'A refund from {organization}',
                'Hello {name}. {organization} has refunded {amount} of your payment {reference}.'),
            self::entry(self::PAYMENT_UNAPPLIED, 'Your payment to {organization}',
                'Hello {name}. {organization} received your payment of {amount}. {reason} {outcome}'),
        ];
    }

    /**
     * Send one notice about its record, where its reason still holds.
     *
     * @param  string  $key  One of the five keys.
     * @param  string  $recordId  The public id of its invoice, payment or refund.
     * @return bool Whether it was handed to the notifier: false for a record gone, one an import brought,
     *              an invoice nothing is owed on any more, an invoice its payer's credit did not pay in full,
     *              or a payment that left no credit awaiting a decision.
     *
     * @throws \LogicException For a key that is not one of the five, or a transaction open.
     * @throws MessageNotYetSent When a transport could not take a message to one of the payer's addresses
     *                           now; the others are sent all the same.
     */
    public function send(string $key, string $recordId): bool
    {
        $values = match ($key) {
            self::INVOICE_RAISED => $this->invoiceValues($recordId),
            self::PAYMENT_RECEIVED => $this->paymentValues($recordId),
            self::PAID_WITH_CREDIT => $this->paidWithCreditValues($recordId),
            self::REFUND_MADE => $this->refundValues($recordId),
            self::PAYMENT_UNAPPLIED => $this->unappliedValues($recordId),
            default => throw new \LogicException("The ledger sends no notice {$key}."),
        };
        if ($values === null) {
            return false;
        }
        [$payer, $parameters, $origin] = $values + [2 => $key.'.'.$recordId];
        $parameters = ['name' => $payer->display_name, 'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), ...$parameters];
        $waiting = null;
        foreach ($this->person->of($payer, $parameters) as $target) {
            try {
                $this->notifier->send($key, $target, $origin);
            } catch (MessageNotYetSent $notYet) {
                $waiting ??= $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }

        return true;
    }

    /**
     * What the invoice's notice says, where it is still owed on.
     *
     * @param  string  $invoiceId  The invoice.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function invoiceValues(string $invoiceId): ?array
    {
        $invoice = $this->reader->invoice($invoiceId);
        if (! $invoice instanceof Invoice || $invoice->brought_by_import) {
            return null;
        }
        $view = $this->reader->view($invoice);
        if ($view->owed() === 0) {
            return null;
        }
        $payAt = FrontendLinks::of($this->frontendHome)->to(FrontendPaths::PORTAL);

        return [$view->payer, [
            'reference' => LedgerReferences::of($invoice->public_id),
            'amount' => LedgerAmounts::words(new Money($view->owed(), $invoice->currency)),
            'dueOn' => $invoice->due_on,
            'payAt' => $payAt,
        ]];
    }

    /**
     * What the payment's notice says.
     *
     * @param  string  $paymentId  The payment.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function paymentValues(string $paymentId): ?array
    {
        $payment = $this->reader->payment($paymentId);
        if (! $payment instanceof Payment || $payment->brought_by_import) {
            return null;
        }
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();

        return $payer === null ? null : [$payer, [
            'reference' => LedgerReferences::of($payment->public_id),
            'amount' => LedgerAmounts::words(new Money($payment->amount, $payment->currency)),
            self::NOTES => $this->notes($payment, $payer),
        ]];
    }

    /**
     * What the receipt of a payment says about the lines it paid something of, in their order, each
     * sentence once: what the part that owns each line's type answers ({@see ReceiptSentences}).
     *
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Whom the receipt goes to.
     */
    private function notes(Payment $payment, Person $payer): string
    {
        $lines = InvoiceLine::query()->whereIn('id', PaymentAllocation::query()->where('payment_id', $payment->id)->select('invoice_line_id'))->orderBy('id')->get();
        $said = [];
        foreach ($lines as $line) {
            $sentence = $this->sentences->of($line->type)?->getSentence($line, $payer) ?? '';
            if ($sentence !== '') {
                $said[$sentence] = true;
            }
        }

        return implode(' ', array_keys($said));
    }

    /**
     * What the receipt of an invoice its payer's credit paid in full says, where it still stands so: what
     * the credit paid of it, and its reference.
     *
     * @param  string  $invoiceId  The invoice.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function paidWithCreditValues(string $invoiceId): ?array
    {
        $invoice = $this->reader->invoice($invoiceId);
        if (! $invoice instanceof Invoice || $invoice->brought_by_import) {
            return null;
        }
        $view = $this->reader->view($invoice);
        $spent = (int) PaymentAllocation::query()->whereIn('invoice_line_id', InvoiceLine::query()->where('invoice_id', $invoice->id)->select('id'))->whereNotNull('credit_id')->sum('amount');
        if ($view->owed() !== 0 || $spent <= 0) {
            return null;
        }

        return [$view->payer, [
            'reference' => LedgerReferences::of($invoice->public_id),
            'amount' => LedgerAmounts::words(new Money($spent, $invoice->currency)),
        ]];
    }

    /**
     * What the notice of a payment not applied says: its amount, the reason its credit awaiting a decision
     * keeps, and what becomes of that credit, worked out now; with the notice's own record, which names the
     * payment and which of the two outcomes it is, `refunding` or `held`, so each is sent once.
     *
     * @param  string  $paymentId  The payment.
     * @return ?array{0: Person, 1: array<string, string>, 2: string}
     */
    private function unappliedValues(string $paymentId): ?array
    {
        $payment = $this->reader->payment($paymentId);
        if (! $payment instanceof Payment || $payment->brought_by_import) {
            return null;
        }
        $credit = Credit::query()->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->where('awaiting_decision', true)->orderBy('id')->first();
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($credit === null || $payer === null) {
            return null;
        }
        $refund = LedgerAmounts::words(new Money($credit->amount, $credit->currency));
        $refunding = $this->underWay->isCreditRefundedBySystem($payment);

        return [$payer, [
            'amount' => LedgerAmounts::words(new Money($payment->amount, $payment->currency)),
            'reason' => $credit->reason,
            'outcome' => $refunding ? "{$refund} is being refunded to the payment method you used." : "{$refund} is held as credit until an admin decides whether to refund it or let you spend it.",
        ], self::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.'.($refunding ? 'refunding' : 'held')];
    }

    /**
     * What the refund's notice says.
     *
     * @param  string  $refundId  The refund.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function refundValues(string $refundId): ?array
    {
        $refund = Refund::query()->where('public_id', $refundId)->first();
        $payment = $refund === null ? null : Payment::query()->whereKey($refund->payment_id)->first();
        $payer = $payment === null ? null : Person::query()->whereKey($payment->payer_person_id)->first();
        if ($refund === null || $payment === null || $payer === null) {
            return null;
        }
        $amount = $this->reader->refundTotal($refund);

        return [$payer, [
            'reference' => LedgerReferences::of($payment->public_id),
            'amount' => LedgerAmounts::words(new Money($amount, $payment->currency)),
        ]];
    }

    /**
     * One notice to a payer, by email and a direct chat message, on every channel the payer has (NTF-9).
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     * @param  list<string>  $carried  The parameters every message of it carries, whatever its wording.
     */
    private static function entry(string $key, string $subject, string $body, array $carried = []): NotificationEntry
    {
        $samples = self::SAMPLES;
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);
        $samples = array_intersect_key($samples, array_flip($named[1]));

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            group: NotificationGroup::Billing,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: true,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: $samples,
            alwaysCarried: $carried,
        );
    }
}
