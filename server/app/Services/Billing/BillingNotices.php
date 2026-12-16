<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Payments\PaymentMethods;
use App\Services\SignInPages\FrontendHome;
use App\Support\Billing\CardExpiringReason;
use App\Support\Billing\NoSavedMethodReason;
use App\Support\Billing\RenewalComingReason;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The billing schedule's four notices to a payer, sent ahead of a renewal (docs/design.md PAY-20, R669,
 * MSG-2, NTF-9): a yearly renewal coming, with the day and the amount, since the amount is large and long
 * forgotten; a saved card that expires before the next renewal, with the way to save another; a saved card
 * that has expired, with the next day something would be charged to it and the way to save another; and a
 * payer who holds no saved method that can be charged, with the way to save one. Each is sent by a job the
 * announcer pushes once, and checks its reason when it is sent: a renewal that will not fall on that day
 * after all, a card no longer the saved one, and a payer who saved a method meanwhile, tell nothing. None
 * may be switched off, since each is about the person's own money (NTF-3), and the two about a card go on
 * every channel the payer has, whatever they chose, since missing one costs them their membership (NTF-9),
 * and so are told as {@see PersonOfHook} tells a person: by email at the address they sign in with as well,
 * where their messages go to another. The other two go where the payer's messages go.
 */
final readonly class BillingNotices
{
    /** A yearly renewal coming. */
    public const string RENEWAL_COMING = 'billing.renewalComing';

    /** A saved card that expires before the next renewal. */
    public const string CARD_EXPIRING = 'billing.cardExpiring';

    /** A saved card that has expired, with something still to be charged to it. */
    public const string CARD_EXPIRED = 'billing.cardExpired';

    /** A payer who holds no saved method that can be charged before the next renewal. */
    public const string NO_SAVED_METHOD = 'billing.noSavedMethod';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'plan' => 'Sample Plan', 'renewsOn' => 'the day it renews', 'amount' => '$250.00', 'lastFour' => '4242', 'payAt' => 'the portal\'s address'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  MembershipRepository  $memberships  The membership that renews.
     * @param  MembershipDueItems  $due  When it renews, at what plan, and who pays.
     * @param  PaymentMethods  $methods  The saved card.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  PersonOfHook  $person  Tells the payer of a card at each of their addresses.
     */
    public function __construct(
        private Notifier $notifier,
        private MembershipRepository $memberships,
        private MembershipDueItems $due,
        private PaymentMethods $methods,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private PersonOfHook $person,
    ) {}

    /**
     * The four, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::RENEWAL_COMING, 'Your membership with {organization} renews soon', RenewalComingReason::class,
                'Hello {name}. Your {plan} membership with {organization} renews on {renewsOn}, and {amount} will be charged then.'),
            self::entry(self::CARD_EXPIRING, 'Your saved card expires before your renewal', CardExpiringReason::class,
                'Hello {name}. The card ending {lastFour} that {organization} charges expires before your next renewal on {renewsOn}. You can save another at {payAt}.', everywhere: true),
            self::entry(self::CARD_EXPIRED, 'Your saved card has expired', CardExpiringReason::class,
                'Hello {name}. The card ending {lastFour} that {organization} charges has expired, so your next payment on {renewsOn} cannot be charged to it. You can save another at {payAt}.', everywhere: true),
            self::entry(self::NO_SAVED_METHOD, 'Save a payment method before your renewal', NoSavedMethodReason::class,
                'Hello {name}. Your next renewal with {organization} is on {renewsOn}, and there is no saved payment method to charge it to. You can save one at {payAt}.'),
        ];
    }

    /**
     * Send one notice about a renewal, where its reason still holds.
     *
     * @param  string  $key  One of the four keys.
     * @param  string  $subjectId  The public id of the membership that renews, of the saved card, or of the payer with none that can be charged.
     * @param  string  $renewsOn  The day it renews, `Y-m-d`: for a card that has expired, the next day something would be charged to it.
     * @return bool Whether it was handed to the notifier: false for a record gone.
     *
     * @throws \LogicException For a key that is not one of the four, or a transaction open.
     * @throws MessageNotYetSent When a transport could not take a message to one of the payer's addresses
     *                           now; the others are sent all the same.
     */
    public function send(string $key, string $subjectId, string $renewsOn): bool
    {
        $values = match ($key) {
            self::RENEWAL_COMING => $this->renewalValues($subjectId),
            self::CARD_EXPIRING, self::CARD_EXPIRED => $this->cardValues($subjectId),
            self::NO_SAVED_METHOD => $this->payerValues($subjectId),
            default => throw new \LogicException("The billing part sends no notice {$key}."),
        };
        if ($values === null) {
            return false;
        }
        [$payer, $parameters] = $values;
        $parameters = [
            'name' => $payer->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'renewsOn' => $renewsOn,
            'subjectId' => $subjectId,
            ...$parameters,
        ];
        $targets = in_array($key, [self::CARD_EXPIRING, self::CARD_EXPIRED], true)
            ? $this->person->of($payer, $parameters)
            : [new NotificationTarget(Recipient::person($payer), $parameters)];
        $waiting = null;
        foreach ($targets as $target) {
            try {
                $this->notifier->send($key, $target, $key.'.'.$subjectId.'.'.$renewsOn);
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
     * What the renewal's notice says: its payer, plan and price, on the day it is next charged its price,
     * past any free months left.
     *
     * @param  string  $membershipId  The membership.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function renewalValues(string $membershipId): ?array
    {
        $membership = $this->memberships->find($membershipId);
        $renewsOn = $membership === null ? null : $this->due->nextChargedOf($membership);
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
            'payAt' => $this->payAt(),
        ]];
    }

    /**
     * What the notice to a payer with no saved method that can be charged says: the payer, and where to
     * save one.
     *
     * @param  string  $payerId  The payer.
     * @return ?array{0: Person, 1: array<string, string>}
     */
    private function payerValues(string $payerId): ?array
    {
        $payer = Person::query()->where('public_id', $payerId)->first();

        return $payer === null ? null : [$payer, ['payAt' => $this->payAt()]];
    }

    /**
     * Where a payer saves a payment method: the portal.
     */
    private function payAt(): string
    {
        return FrontendLinks::of($this->frontendHome)->to(FrontendPaths::PORTAL);
    }

    /**
     * One notice to a payer, by email or a direct chat message, which a person cannot switch off.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  The email's subject.
     * @param  class-string<RenewalComingReason|CardExpiringReason|NoSavedMethodReason>  $reason  Its reason check.
     * @param  string  $body  Its words.
     * @param  bool  $everywhere  Whether it goes on every channel the payer has, whatever they chose (NTF-9).
     */
    private static function entry(string $key, string $subject, string $reason, string $body, bool $everywhere = false): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            group: NotificationGroup::BillingAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: $everywhere,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            reason: $reason,
        );
    }
}
