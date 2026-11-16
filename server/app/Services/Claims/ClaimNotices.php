<?php

declare(strict_types=1);

namespace App\Services\Claims;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\Payments\PaymentMethods;
use App\Services\Permissions\RoleHoldings;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The claims part's one notice (docs/design.md NTF-9, W-72): a claimed record that holds a saved payment
 * method or a role is told of on every channel the person has, whatever they chose, since the address
 * the claim was made from may be the one an intruder reads. It goes by email and by direct message, in a
 * long and a short version; text is kept for the three notices that may use it. It is sent by the job
 * the claim pushes, outside any transaction, once for one claim, and asks first that the person still
 * signs in here ({@see ClaimStillStands}).
 */
final readonly class ClaimNotices
{
    /** A record was claimed. */
    public const string CLAIMED = 'claims.recordClaimed';

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  SettingsReader  $settings  The organization's name and time zone.
     * @param  PaymentMethods  $methods  Whether the person has a saved method.
     * @param  RoleHoldings  $roles  Whether the person holds a role.
     * @param  SignInAddresses  $signInAddresses  The address the record was claimed with.
     * @param  PersonRecords  $people  Finds the person.
     */
    public function __construct(
        private Notifier $notifier,
        private SettingsReader $settings,
        private PaymentMethods $methods,
        private RoleHoldings $roles,
        private SignInAddresses $signInAddresses,
        private PersonRecords $people,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::CLAIMED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: true,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('Your member record was claimed', 'Hello {name}. Your {organization} member record was claimed at {when}, and a sign-in was set up for it with the address {address}. If that was not you, tell an admin at once.'),
                    Wording::short('Your {organization} member record was claimed at {when}, with the address {address}. If that was not you, tell an admin at once.'),
                ],
                samples: ['name' => 'Sample Person', 'organization' => 'Organization name', 'when' => 'the time it was claimed', 'address' => 'person@example.org'],
                reason: ClaimStillStands::class,
            ),
        ];
    }

    /**
     * Tell a person their record was claimed, by the claim's link that made the claim, as {@see tell()}
     * does; nothing where the person or a used link is not found.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $linkId  The claim's link's public id.
     */
    public function tellOf(string $personId, string $linkId): void
    {
        $person = $this->people->find($personId);
        $link = SignInLink::query()->where('public_id', $linkId)->where('type', LinkType::Claim->value)->first();
        if ($person !== null && $link?->used_at !== null) {
            $this->tell($person, $link->used_at, $linkId);
        }
    }

    /**
     * Tell a person their record was claimed, on every channel they have, where it holds a saved method or
     * a role; nothing for any other.
     *
     * @param  Person  $person  The person, who signs in here now.
     * @param  \DateTimeInterface  $claimedAt  When.
     * @param  string  $origin  The claim's link's public id, so a job run twice tells once.
     */
    public function tell(Person $person, \DateTimeInterface $claimedAt, string $origin): void
    {
        $address = $this->signInAddresses->of($person)?->value;
        if ($address === null || ($this->methods->savedFor($person) === null && $this->roles->of($person->id)->roles === [])) {
            return;
        }
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $this->notifier->send(self::CLAIMED, new NotificationTarget(Recipient::person($person), [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'when' => CarbonImmutable::instance($claimedAt)->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC')->format('Y-m-d H:i T'),
            'address' => $address,
        ]), $origin);
    }
}
