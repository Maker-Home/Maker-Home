<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\RoomBook;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventPlaceKind;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of registrations for events (docs/design.md MSG-2, EVT-3, EVT-29): a registration
 * confirmed, which says when and where, and for an online event carries its link, which nobody but the
 * people registered and the admins is given; and a registration canceled because its payment did not go
 * through. Each goes to the person registered, or to the guardian who registered them. Each is sent by a
 * job the part pushes in the transaction that caused it, so a change rolled back tells nobody, and checks
 * when it is sent that its reason still holds. Neither may be switched off, as each is about the person's
 * own registration (NTF-3). The notifier sends nothing twice for one cause.
 */
final readonly class RegistrationNotices
{
    /** A registration confirmed. */
    public const string REGISTERED = 'events.registered';

    /** A registration canceled because its payment did not go through. */
    public const string NOT_PAID = 'events.registrationNotPaid';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'event' => 'Sample class', 'person' => 'Sample Person', 'when' => 'Saturday 4 May at 6:00 pm', 'where' => 'Room one'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  RegistrationReader  $reader  The registration as it stands when the notice is sent.
     * @param  EventBook  $events  Its event's meetings.
     * @param  RoomBook  $rooms  Its event's room.
     * @param  EventDays  $days  The organization's time of a meeting.
     * @param  SettingsReader  $settings  The organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationReader $reader,
        private EventBook $events,
        private RoomBook $rooms,
        private EventDays $days,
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
            self::entry(self::REGISTERED, 'You are registered for {event}',
                'Hello {name}. The registration of {person} for {event} with {organization} is confirmed. It starts {when}, at {where}.'),
            self::entry(self::NOT_PAID, 'Your registration for {event} was canceled',
                'Hello {name}. The payment for the registration of {person} for {event} with {organization} did not go through, so the registration was canceled and its seat let go. Check your saved card, then register again if seats are left.'),
        ];
    }

    /**
     * Send one notice about a registration, where its reason still holds.
     *
     * @param  string  $key  One of the two keys.
     * @param  string  $registrationId  The registration's public id.
     * @return bool Whether it was handed to the notifier: false for a registration gone, and one that no
     *              longer stands as the notice says.
     *
     * @throws \LogicException For a key that is not one of the two.
     */
    public function send(string $key, string $registrationId): bool
    {
        if (! in_array($key, [self::REGISTERED, self::NOT_PAID], true)) {
            throw new \LogicException("The registrations send no notice {$key}.");
        }
        $registration = $this->reader->find($registrationId);
        if ($registration === null || ($key === self::REGISTERED ? $registration->canceled_at !== null || $registration->confirmed_at === null : $registration->canceled_at === null)) {
            return false;
        }
        $event = Event::query()->whereKey($registration->event_id)->firstOrFail();
        $person = Person::query()->whereKey($registration->person_id)->first();
        if ($person === null) {
            return false;
        }
        $to = $registration->reason === null && $registration->registered_by_person_id !== $registration->person_id
            ? Person::query()->whereKey($registration->registered_by_person_id)->first() ?? $person
            : $person;
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;
        $parameters = [
            'name' => $to->name,
            'person' => $to->id === $person->id ? 'you' : $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'event' => $event->title,
            'when' => $first === null ? 'at a time still to be set' : $this->days->local($first->starts_at)->format('l j F \a\t g:i a'),
            'where' => $this->where($event),
        ];
        $this->notifier->send($key, new NotificationTarget(Recipient::person($to), $parameters), $key.'.'.$registration->public_id);

        return true;
    }

    /**
     * Where an event is, in words: its room's name, an online event's link, or the words of a place
     * elsewhere.
     *
     * @param  Event  $event  The event.
     */
    private function where(Event $event): string
    {
        return match ($event->place_kind) {
            EventPlaceKind::Room => $event->room_id === null ? 'a room still to be set' : ($this->rooms->byKeys([$event->room_id])[$event->room_id]->name ?? 'a room still to be set'),
            EventPlaceKind::Online => $event->online_link === null ? 'online, by a link still to be sent' : 'online, at '.$event->online_link,
            EventPlaceKind::Elsewhere => $event->place_words ?? 'a place still to be set',
            null => 'a place still to be set',
        };
    }

    /**
     * One notice to the person registered or their guardian, by email or a direct chat message.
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
