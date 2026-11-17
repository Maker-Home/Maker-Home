<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of the waitlists of extra services (docs/design.md SVC-10, MSG-2), each to the person on the
 * list: a unit offered, held for them until a moment; and an offer that ran out, after which they keep
 * their place. The offer's link opens the Services page of the portal, behind the sign-in, and acts on
 * nothing. Each is sent by a job the waitlist pushes in the transaction that caused it, and checks when it
 * is sent that its reason still holds: an offer taken, declined or ended since tells nothing. Neither may be
 * switched off, as each is about a unit held for the person (NTF-3). The notifier sends nothing twice for
 * one offer.
 */
final readonly class ServiceWaitlistNotices
{
    /** A unit offered. */
    public const string OFFERED = 'service.waitlistOffered';

    /** An offer that ran out. */
    public const string PASSED = 'service.waitlistPassed';

    /** The path of the portal's Services page, under the frontend's address. */
    public const string SERVICES_PATH = '/portal/services';

    /** The two keys. */
    private const array KEYS = [self::OFFERED, self::PASSED];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'service' => 'Sample service',
        'until' => 'Friday 3 May at 6:00 pm',
        'link' => 'https://members.example.org/portal/services',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  ServiceWaitlistReader  $reader  The entry as it stands when the notice is sent.
     * @param  SettingsReader  $settings  The organization's name, time zone and the frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private ServiceWaitlistReader $reader,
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
            self::entry(self::OFFERED, 'A unit of {service} is held for you',
                'Hello {name}. A unit of {service} with {organization} is free and is held for you until {until}. Take it on your Services page: {link}'),
            self::entry(self::PASSED, 'The unit of {service} is no longer held for you',
                'Hello {name}. The unit of {service} with {organization} offered to you is no longer held for you. You keep your place on the waitlist.'),
        ];
    }

    /**
     * Send one notice about an entry, where it still stands as the notice says.
     *
     * @param  string  $key  One of the two keys.
     * @param  string  $entryId  The entry's public id.
     * @param  string  $cause  The moment the offer it is about runs out, `U.u`.
     * @return bool Whether it was handed to the notifier: false for an entry gone or ended, or an offer that
     *              is no longer the live one.
     *
     * @throws \LogicException For a key that is not one of the two.
     */
    public function send(string $key, string $entryId, string $cause): bool
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new \LogicException("The waitlists of services send no notice {$key}.");
        }
        $entry = $this->reader->find($entryId);
        if ($entry === null || $entry->ended_at !== null) {
            return false;
        }
        if ($key === self::OFFERED && ! ($this->reader->offerLive($entry) && $entry->offer_expires_at?->format('U.u') === $cause)) {
            return false;
        }
        $person = Person::query()->whereKey($entry->person_id)->firstOrFail();
        $service = Service::query()->whereKey($entry->service_id)->firstOrFail();
        $until = $entry->offer_expires_at === null ? '' : $entry->offer_expires_at->setTimezone($this->zone())->format('l j F \a\t g:i a');
        $parameters = [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'service' => $service->name,
            'until' => $until,
            'link' => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::SERVICES_PATH,
        ];
        $this->notifier->send($key, new NotificationTarget(Recipient::person($person), $parameters), $key.'.'.$entry->public_id.'.'.$cause);

        return true;
    }

    /**
     * The organization's time zone; UTC where the setting names none.
     */
    private function zone(): \DateTimeZone
    {
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);

        return new \DateTimeZone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }

    /**
     * One notice to the person on the list, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            typedParameters: ['name' => 'there'],
        );
    }
}
