<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\ItemPrice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PaidLine;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * The receipt of a donation (docs/design.md PAY-18, MSG-2, SEC-14): `donation.received`, sent to the payer
 * for each line of a donation paid in full, whether it was given with a saved method, through a purchase
 * where a card was entered, as a line added to another purchase, or as a month of a monthly donation. Its
 * starting words give the organization's name, the amount, what it went toward, the day, and that nothing
 * was given in return; the treasurer replaces them on the notifications page. A recurring donation's
 * receipt, monthly or yearly, while it runs, says that it can be stopped at any time by signing in, at the
 * address of the portal's Store, where recurring items are stopped; where the payer has not set up their
 * sign-in yet, it says that a separate email lets them set it up. That sentence is carried at the end of a
 * wording that leaves it out, and it holds no link that signs anybody in. It is the donation's one notice: no notice
 * of an item taken goes with it. It may not be switched off, since it is about the person's own money
 * (NTF-3), and the notifier sends nothing twice for one line. Nothing a person typed goes to an address
 * nobody confirmed: a visitor's name gives way to a neutral word there.
 */
final readonly class DonationReceipts
{
    /** A donation received. */
    public const string RECEIVED = 'donation.received';

    /** The name of the value that holds the sentence saying how a recurring donation is stopped. */
    public const string STOP = 'stop';

    /** The words saying how a recurring donation is stopped, before the Store's address, by its term. */
    public const array STOP_WORDS = [
        'monthly' => 'You can stop your monthly donation at any time by signing in',
        'yearly' => 'You can stop your yearly donation at any time by signing in',
    ];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'amount' => '$25.00',
        'item' => 'Snacks for the space',
        'day' => 'the day it was given',
        self::STOP => self::STOP_WORDS['monthly'].' at https://members.example.org'.RecurringItemStopSentences::STORE_PATH.'.',
    ];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  LedgerReader  $ledger  What the line came to.
     * @param  RecurringItemReader  $reader  The recurring item a recurring donation's line is for.
     * @param  RecurringItemStopSentences  $stopping  The sentence that says how it is stopped.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  MembershipDays  $days  Today, the day a gift is paid.
     * @param  Dispatcher  $jobs  Pushes the job that sends it.
     * @param  LoggerInterface  $log  Notes what was not sent, by the line's id alone.
     */
    public function __construct(
        private Notifier $notifier,
        private LedgerReader $ledger,
        private RecurringItemReader $reader,
        private RecurringItemStopSentences $stopping,
        private SettingsReader $settings,
        private MembershipDays $days,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * The receipt, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Thank you for your donation to {organization}';
        $body = 'Hello {name}. {organization} has received your donation of {amount} toward {item} on {day}. No goods or services were given in return. Thank you. {stop}';

        return [new NotificationEntry(
            key: self::RECEIVED,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            typedParameters: ['name' => 'there'],
            alwaysCarried: [self::STOP],
        )];
    }

    /**
     * Push the job that sends the receipt of a line of a donation paid in full, inside the payment's
     * transaction, so a payment rolled back tells nobody. A line of any other type is passed by.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    public function paid(PaidLine $paid): void
    {
        if ($paid->line->type !== InvoiceLineType::Donation || $paid->invoice->brought_by_import) {
            return;
        }
        $this->jobs->dispatch(new SendDonationReceipt($paid->line->public_id, $this->days->today()));
    }

    /**
     * Send the receipt of a line of a donation, once.
     *
     * @param  string  $lineId  The line's public id.
     * @param  string  $day  The day it was paid, `Y-m-d`.
     * @return bool Whether it was handed to the notifier: false for a line gone, of another type, not paid
     *              in full, one for which nothing was paid, as one waived, or whose payer is gone. It states
     *              what was paid.
     *
     * @throws \LogicException Inside a transaction, as the notifier says.
     */
    public function send(string $lineId, string $day): bool
    {
        $line = InvoiceLine::query()->where('public_id', $lineId)->first();
        $invoice = $line === null ? null : Invoice::query()->whereKey($line->invoice_id)->first();
        $figures = $line === null ? null : ($this->ledger->figures([$line->id])[$line->id] ?? null);
        $payer = $invoice === null ? null : Person::query()->whereKey($invoice->presentPayerKey())->first();
        if ($line === null || $line->type !== InvoiceLineType::Donation || $invoice === null || $figures === null || ! $figures->paidInFull || $figures->paid <= 0 || $payer === null) {
            $this->log->info('No receipt of a donation sent: the line is gone, nothing was paid for it, or it has no payer', ['lineId' => $lineId]);

            return false;
        }
        $parameters = [
            'name' => $payer->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'amount' => LedgerAmounts::words(new Money($figures->paid, $invoice->currency)),
            'item' => $line->words,
            'day' => $day,
        ];
        $parameters[self::STOP] = $this->stopSentence($line, $payer);
        $this->notifier->send(self::RECEIVED, new NotificationTarget(Recipient::person($payer), $parameters), self::RECEIVED.'.'.$lineId);

        return true;
    }

    /**
     * The sentence that says how the recurring donation a line is for, monthly or yearly, is stopped, in the
     * words of its own term ({@see RecurringItemStopSentences}); empty for a gift given once, or a donation
     * that no longer runs.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  Person  $payer  Who paid it, whom the receipt goes to.
     */
    private function stopSentence(InvoiceLine $line, Person $payer): string
    {
        $holding = $this->reader->find($line->for_record);
        $price = $holding === null ? null : ItemPrice::query()->whereKey($holding->item_price_id)->first();
        $words = $price === null ? null : (self::STOP_WORDS[$price->term->value] ?? null);

        return $holding === null || $words === null ? '' : $this->stopping->sentence($holding, $payer, $words);
    }
}
