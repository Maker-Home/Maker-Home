<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The one notice of purchases (docs/design.md PAY-2, MSG-2): a buyer whose payment was taken for what could
 * not be given is told so, once, in words that carry nothing they typed, and that the money is kept for
 * them until an admin decides.
 */
final readonly class PurchaseNotices
{
    /** A purchase paid whose thing could not be given. */
    public const string UNFULFILLED = 'purchase.unfulfilled';

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  Purchases  $purchases  Whether a purchase placed paid its invoice.
     */
    public function __construct(
        private Notifier $notifier,
        private SettingsReader $settings,
        private Purchases $purchases,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Your payment to {organization}';
        $body = 'Your payment of {amount} to {organization} was received, but what it was for could not be given. The money is kept for you, and an admin will be in touch about it.';

        return [new NotificationEntry(
            key: self::UNFULFILLED,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: ['organization' => 'Organization name', 'amount' => '25.00 USD'],
            typedParameters: [],
        )];
    }

    /**
     * Tell the buyer of a purchase that ended unfulfilled, or that was placed while its payment did not pay
     * its invoice, so the money waits for a decision. Outside any transaction.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @return bool Whether it was handed to the notifier: false for a purchase gone, given whole, or with no buyer.
     */
    public function sendUnfulfilled(string $purchaseId): bool
    {
        $purchase = Purchase::query()->where('public_id', $purchaseId)->first();
        if ($purchase === null || $purchase->buyer_person_id === null) {
            return false;
        }
        $notGiven = $purchase->unfulfilled_reason !== null || ($purchase->completed_at !== null && ! $this->purchases->invoicePaidInFull($purchase));
        if (! $notGiven) {
            return false;
        }
        $buyer = Person::query()->whereKey($purchase->buyer_person_id)->first();
        if ($buyer === null) {
            return false;
        }
        $this->notifier->send(self::UNFULFILLED, new NotificationTarget(Recipient::person($buyer), [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'amount' => LedgerAmounts::words(new Money($purchase->total_amount, $purchase->currency)),
        ]), self::UNFULFILLED.'.'.$purchase->public_id);

        return true;
    }
}
