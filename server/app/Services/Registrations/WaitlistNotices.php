<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The five notices of a place on a session's waitlist (EVT-31, MSG-2): joining, from an
 * address alone; a seat offered; the reminder of an offer about to run out; an offer that passed; and, where
 * everyone waiting is told, a seat that opened, which goes to whoever signs up first. None can be turned
 * off, and none carries anything a person typed. The link of the first four is a secret parameter, made in
 * the worker that sends it; the seat that opened links to the session's own page. The offer and its reminder
 * go only while the offer they are about is still live, and the seat that opened only while the place is
 * still told of that opening; the notifier sends nothing twice for one cause.
 */
final readonly class WaitlistNotices
{
    /** A place taken from an address alone. */
    public const string JOINED = 'events.waitlistJoined';

    /** A seat offered. */
    public const string OFFERED = 'events.waitlistOffered';

    /** The reminder of an offer about to run out. */
    public const string REMINDER = 'events.waitlistPlace';

    /** An offer that passed. */
    public const string PASSED = 'events.waitlistPassed';

    /** A seat that opened, told to everyone waiting. */
    public const string OPENED = 'events.waitlistOpened';

    /** The five keys. */
    private const array KEYS = [self::JOINED, self::OFFERED, self::REMINDER, self::PASSED, self::OPENED];

    /** The path of the frontend's page of a session, before its id. */
    private const string EVENT_PAGE_PATH = FrontendPaths::SESSION;

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'event' => 'Sample class',
        'when' => 'Saturday 4 May at 6:00 pm',
        'until' => 'Friday 3 May at 6:00 pm',
        'terms' => 'It is held for you until Friday 3 May at 6:00 pm.',
        'link' => 'https://members.example.org/waitlist/open?secret=sample',
        'sessionLink' => 'https://members.example.org/sessions/sample',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  WaitlistReader  $reader  The place as it stands when the notice is sent.
     * @param  WaitlistLinks  $links  Makes the link.
     * @param  RegistrationNotices  $registrationNotices  The session's facts, as every notice of a registration
     *                                                    says them.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private Notifier $notifier,
        private WaitlistReader $reader,
        private WaitlistLinks $links,
        private RegistrationNotices $registrationNotices,
        private SessionDays $days,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The five, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::JOINED, [Channel::Email], 'You are on the waitlist for {event}', 'You are on the waitlist for {event}. See your place or leave the list: {link}'),
            self::entry(self::OFFERED, [Channel::Email, Channel::ChatDirectMessage], 'A seat has opened at {event}', 'A seat has opened at {event}, {when}. {terms} Take it or pass it on: {link}'),
            self::entry(self::REMINDER, [Channel::Email, Channel::ChatDirectMessage, Channel::Text], 'Your seat at {event} is held until {until}', 'Your seat at {event} is held until {until}. Take it: {link}'),
            self::entry(self::PASSED, [Channel::Email, Channel::ChatDirectMessage], 'The seat at {event} is no longer held for you', 'The seat at {event} is no longer held for you. You keep your place.'),
            self::entry(self::OPENED, [Channel::Email, Channel::ChatDirectMessage], 'A seat has opened at {event}', 'A seat has opened at {event}, {when}. It goes to whoever signs up first: {sessionLink}'),
        ];
    }

    /**
     * Send one notice about a place, where it still stands as the notice says.
     *
     * @param  string  $key  One of the five keys.
     * @param  string  $entryId  The place's public id.
     * @param  ?string  $cause  The moment the offer it is about runs out, or the moment the place was told of
     *                          the seat that opened; null for the joining.
     * @return bool Whether it was handed to the notifier: false for a place gone or ended, an offer not live,
     *              an opening other than the one the place is told of, or no first-party frontend for its
     *              link.
     *
     * @throws \LogicException For a key that is not one of the five.
     */
    public function send(string $key, string $entryId, ?string $cause = null): bool
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new \LogicException("The waitlist sends no notice {$key}.");
        }
        $entry = $this->reader->find($entryId);
        if ($entry === null || ($entry->ended_at !== null && $key !== self::PASSED)) {
            return false;
        }
        $live = $this->reader->offerLive($entry) && $entry->offer_expires_at?->format('U.u') === $cause;
        if (in_array($key, [self::OFFERED, self::REMINDER], true) && ! $live) {
            return false;
        }
        if ($key === self::OPENED && $entry->opening_told_at?->format('U.u') !== $cause) {
            return false;
        }
        $session = Session::query()->whereKey($entry->session_id)->firstOrFail();
        $details = $this->registrationNotices->getSessionDetails($session);
        $until = $entry->offer_expires_at === null ? '' : $this->days->local($entry->offer_expires_at)->format('l j F \a\t g:i a');
        $parameters = ['event' => $details['event'], 'when' => $details['when'], 'until' => $until, 'terms' => $entry->offer_shared ? 'It goes to the first person on the waitlist who takes it.' : "It is held for you until {$until}."];
        $secrets = [];
        if ($key === self::OPENED) {
            $frontend = FrontendLinks::of($this->frontendHome);
            if (! $frontend->isSet()) {
                return false;
            }
            $parameters = ['event' => $details['event'], 'when' => $details['when'], 'sessionLink' => $frontend->to(self::EVENT_PAGE_PATH.$session->public_id)];
        } elseif ($key !== self::PASSED) {
            $link = $this->links->link($entry);
            if ($link === null) {
                return false;
            }
            $secrets['link'] = $link;
        }
        $person = $entry->person_id === null ? null : Person::query()->whereKey($entry->person_id)->first();
        $recipient = $person !== null ? Recipient::person($person) : ($entry->address !== null ? Recipient::address($entry->address) : null);
        if ($recipient === null) {
            return false;
        }
        $this->notifier->send($key, new NotificationTarget($recipient, $parameters, $secrets), $key.'.'.$entry->public_id.($cause === null ? '' : '.'.$cause));

        return true;
    }

    /**
     * One notice to the person or address on the list.
     *
     * @param  string  $key  Its key.
     * @param  list<Channel>  $channels  Its channels, in the order they are tried.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, array $channels, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: $channels,
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: $channels === [Channel::Email] ? [Wording::long($subject, $body)] : [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            secretParameters: in_array('link', $named[1], true) ? ['link'] : [],
        );
    }
}
