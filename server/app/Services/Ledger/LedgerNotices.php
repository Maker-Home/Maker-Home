<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerReferences;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The ledger's three notices to a payer (docs/design.md PAY-13, PAY-19, MSG-2, MIG-27), each sent by a job
 * the ledger pushes in the transaction that wrote its row, so a change rolled back tells nobody: a payment
 * received, with the receipt's reference; an invoice raised here and not paid in that transaction, with
 * its reference and the way to pay; and a refund made. None may be switched off, since each is about the
 * person's own money (NTF-3), and none is sent for a row an import brought.
 *
 * The invoice's notice checks its reason when it is sent: an invoice paid by then, in the transaction that
 * raised it or since, tells nothing. The notifier sends nothing twice for one record, so a job tried again
 * tells nobody twice.
 */
final readonly class LedgerNotices
{
    /** An invoice raised and not paid at once. */
    public const string INVOICE_RAISED = 'invoice.raised';

    /** A payment received. */
    public const string PAYMENT_RECEIVED = 'payment.received';

    /** A refund made. */
    public const string REFUND_MADE = 'refund.made';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'reference' => 'K7MZX2NV', 'amount' => '25.00 USD', 'dueOn' => 'the day it is due', 'payAt' => 'the portal\'s address'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  LedgerReader  $reader  What an invoice still owes.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private LedgerReader $reader,
        private SettingsReader $settings,
    ) {}

    /**
     * The three, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::INVOICE_RAISED, 'An invoice from {organization}',
                'Hello {name}. {organization} has raised invoice {reference} for {amount}, due on {dueOn}. You can pay it at {payAt}.'),
            self::entry(self::PAYMENT_RECEIVED, 'Your payment to {organization}',
                'Hello {name}. {organization} has received your payment of {amount}, receipt {reference}. Thank you.'),
            self::entry(self::REFUND_MADE, 'A refund from {organization}',
                'Hello {name}. {organization} has refunded {amount} of your payment {reference}.'),
        ];
    }

    /**
     * Send one notice about its record, where its reason still holds.
     *
     * @param  string  $key  One of the three keys.
     * @param  string  $recordId  The public id of its invoice, payment or refund.
     * @return bool Whether it was handed to the notifier: false for a record gone, one an import brought,
     *              or an invoice nothing is owed on any more.
     *
     * @throws \LogicException For a key that is not one of the three, or a transaction open.
     */
    public function send(string $key, string $recordId): bool
    {
        $values = match ($key) {
            self::INVOICE_RAISED => $this->invoiceValues($recordId),
            self::PAYMENT_RECEIVED => $this->paymentValues($recordId),
            self::REFUND_MADE => $this->refundValues($recordId),
            default => throw new \LogicException("The ledger sends no notice {$key}."),
        };
        if ($values === null) {
            return false;
        }
        [$payer, $parameters] = $values;
        $parameters = ['name' => $payer->name, 'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), ...$parameters];
        $this->notifier->send($key, new NotificationTarget(Recipient::person($payer), $parameters), $key.'.'.$recordId);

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
        $payAt = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').'/portal';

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
        ]];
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
        $amount = (int) RefundLine::query()->where('refund_id', $refund->id)->sum('amount');

        return [$payer, [
            'reference' => LedgerReferences::of($payment->public_id),
            'amount' => LedgerAmounts::words(new Money($amount, $payment->currency)),
        ]];
    }

    /**
     * One notice to a payer, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, string $subject, string $body): NotificationEntry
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
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [new Wording(Channel::Email, $subject, $body), new Wording(Channel::ChatDirectMessage, null, $body)],
            samples: $samples,
            typedParameters: ['name' => 'there'],
        );
    }
}
