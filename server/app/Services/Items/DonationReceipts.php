<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\ItemPrice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PaidLine;
use App\Support\Memberships\Money;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * The receipt of a donation, `donation.received`, sent to the payer for each line of a donation paid in
 * full (PAY-18, MSG-2).
 *
 * It is the donation's one notice, so no notice of an item taken goes with it, and, in the Billing group, it
 * cannot be switched off and goes on every channel the payer has, whatever they chose, by email at the
 * address they sign in with as well, where their messages go to another (NTF-3, NTF-9); the notifier sends
 * nothing twice for one line. A recurring donation's receipt, while the donation runs, carries the one sentence that says how it is
 * stopped ({@see RecurringItemStopSentences}), true for whoever pays it, at the end of a wording that
 * leaves it out, and it holds no link that signs anybody in. The treasurer replaces the starting words on
 * the notifications page.
 */
final readonly class DonationReceipts
{
    /** A donation received. */
    public const string RECEIVED = 'donation.received';

    /** The name of the value that holds the sentence saying how a recurring donation is stopped. */
    public const string STOP = 'stop';

    /** The words saying how a recurring donation is stopped, before the Store's address, by its term. */
    public const array STOP_WORDS = [
        'monthly' => 'You can stop your monthly donation at any time',
        'yearly' => 'You can stop your yearly donation at any time',
    ];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'amount' => '$25.00',
        'item' => 'Sample donation',
        'day' => 'the day it was given',
        self::STOP => self::STOP_WORDS['monthly'].' by signing in at https://members.example.org'.RecurringItemStopSentences::STORE_PATH.'.',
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
     * @param  PersonOfHook  $person  Tells the payer at each of their addresses.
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
        private PersonOfHook $person,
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
            group: NotificationGroup::Billing,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: true,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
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
     * @throws MessageNotYetSent When a transport could not take a message to one of the payer's addresses
     *                           now; the others are sent all the same.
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
        $waiting = null;
        foreach ($this->person->of($payer, $parameters) as $target) {
            try {
                $this->notifier->send(self::RECEIVED, $target, self::RECEIVED.'.'.$lineId);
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
     * The sentence that says how the recurring donation a line is for, monthly or yearly, is stopped, in the
     * words of its own term ({@see RecurringItemStopSentences}); empty for a gift given once, or a donation
     * that runs no more.
     *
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
