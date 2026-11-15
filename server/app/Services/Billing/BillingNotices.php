<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Services\Payments\PaymentMethods;
use App\Support\Billing\CardExpiringReason;
use App\Support\Billing\RenewalComingReason;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The billing schedule's two notices to a payer, sent ahead of a renewal (docs/design.md PAY-20, MSG-2): a
 * yearly renewal coming, with the day and the amount, since the amount is large and long forgotten; and a
 * saved card that runs out before the next renewal, with the way to save another. Each is sent by a job
 * the announcer pushes once for that renewal, and checks its reason when it is sent: a renewal that will
 * not fall on that day after all, and a card no longer the saved one, tell nothing. Neither may be switched
 * off, since each is about the person's own money (NTF-3).
 */
final readonly class BillingNotices
{
    /** A yearly renewal coming. */
    public const string RENEWAL_COMING = 'billing.renewalComing';

    /** A saved card that runs out before the next renewal. */
    public const string CARD_EXPIRING = 'billing.cardExpiring';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'plan' => 'Sample Plan', 'renewsOn' => 'the day it renews', 'amount' => '250.00 USD', 'lastFour' => '4242', 'payAt' => 'the portal\'s address'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  Memberships  $memberships  The membership that renews.
     * @param  MembershipDueItems  $due  When it renews, at what plan, and who pays.
     * @param  PaymentMethods  $methods  The saved card.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private Memberships $memberships,
        private MembershipDueItems $due,
        private PaymentMethods $methods,
        private SettingsReader $settings,
    ) {}

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::RENEWAL_COMING, 'Your membership with {organization} renews soon', RenewalComingReason::class,
                'Hello {name}. Your {plan} membership with {organization} renews on {renewsOn}, and {amount} will be charged then.'),
            self::entry(self::CARD_EXPIRING, 'Your saved card runs out before your renewal', CardExpiringReason::class,
                'Hello {name}. The card ending {lastFour} that {organization} charges runs out before your next renewal on {renewsOn}. You can save another at {payAt}.'),
        ];
    }

    /**
     * Send one notice about a renewal, where its reason still holds.
     *
     * @param  string  $key  One of the two keys.
     * @param  string  $subjectId  The public id of the membership that renews, or of the saved card.
     * @param  string  $renewsOn  The day it renews, `Y-m-d`.
     * @return bool Whether it was handed to the notifier: false for a record gone.
     *
     * @throws \LogicException For a key that is not one of the two, or a transaction open.
     */
    public function send(string $key, string $subjectId, string $renewsOn): bool
    {
        $values = match ($key) {
            self::RENEWAL_COMING => $this->renewalValues($subjectId),
            self::CARD_EXPIRING => $this->cardValues($subjectId),
            default => throw new \LogicException("The billing part sends no notice {$key}."),
        };
        if ($values === null) {
            return false;
        }
        [$payer, $parameters] = $values;
        $parameters = [
            'name' => $payer->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'renewsOn' => $renewsOn,
            'subjectId' => $subjectId,
            ...$parameters,
        ];
        $this->notifier->send($key, new NotificationTarget(Recipient::person($payer), $parameters), $key.'.'.$subjectId.'.'.$renewsOn);

        return true;
    }

    /**
     * What the renewal's notice says: its payer, plan and price.
     *
     * @param  string  $membershipId  The membership.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function renewalValues(string $membershipId): ?array
    {
        $membership = $this->memberships->find($membershipId);
        $renewsOn = $membership === null ? null : $this->due->nextRenewalOf($membership);
        if ($membership === null || $renewsOn === null) {
            return null;
        }
        $plan = $this->due->planFor($membership, $renewsOn);

        return [$this->due->payerOf($membership), ['plan' => $plan->name, 'amount' => LedgerAmounts::words($plan->price())]];
    }

    /**
     * What the card's notice says: its holder and its last digits.
     *
     * @param  string  $methodId  The saved card.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function cardValues(string $methodId): ?array
    {
        $method = $this->methods->find($methodId);
        $person = $method === null ? null : Person::query()->whereKey($method->person_id)->first();
        if ($method === null || $person === null) {
            return null;
        }

        return [$person, [
            'lastFour' => $method->last_four ?? '',
            'payAt' => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').'/portal',
        ]];
    }

    /**
     * One notice to a payer, by email or a direct chat message, which a person cannot switch off.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  The email's subject.
     * @param  class-string<RenewalComingReason|CardExpiringReason>  $reason  Its reason check.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, string $subject, string $reason, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            reason: $reason,
            typedParameters: ['name' => 'there'],
        );
    }
}
