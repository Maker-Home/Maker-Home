<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\HookAnnouncer;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\RegistrationState;
use App\Jobs\NoShows\SettleNoShows;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventNoShow;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Events\EarlyStarts;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The check-ins and the no-shows of a class, meeting by meeting (docs/design.md EVT-9, AGR-6): the one
 * writer of {@see EventCheckIn} and {@see EventNoShow} rows. A registration confirmed for the event is
 * checked in at a meeting once, from the organization's minutes before it starts, or earlier where the
 * caller confirms it ({@see EarlyStarts}); a person not current in everything the event asks to be signed,
 * the agreements its place requires and each its course asks ({@see RegistrationChecks::askedOf()}), is
 * marked as arrived, and is checked in the moment the last of them is current, or at a second check-in
 * once what the event asks no longer holds them. Whether they came late or left early is a
 * mark of the check-in, and so is how many of the registration's guests came: a guest is never checked in
 * alone, and a check-in starts with every guest the registration brings. A check-in records who made it, a
 * person or an integration key that called alone, written by the call that makes the row and by a second
 * check-in that checks in a person who waited; a check-in their signing completes keeps who made the row. A person not come is marked a no-show at a meeting, and a check-in at that meeting
 * clears the mark, so the two are never both there. Removing a registration's last check-in clears its
 * mark of completion, which needs one for as long as it stands. Every change takes its rows in one order:
 * the event's row for share, then the registration's for update, then the check-in's, so two at once take
 * turns, a change and the submission of attendance, which takes the event's row for update, never pass
 * each other, and each reads whether attendance is submitted once it holds the event's row. Once it is
 * submitted only an admin who manages events changes any of them, and a check-in made or removed then
 * pushes the settling of that registration's no-show ladder (EVT-21). `registration.checkedIn` is
 * announced when a person is checked in.
 */
final readonly class CheckIns
{
    /** The words of a check-in or a mark of a registration that was canceled, which the practice class answers too (docs/design.md EVT-48). */
    public const string CANCELED = 'That registration was canceled.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The moment now and the organization's days.
     * @param  RegistrationChecks  $checks  What an event asks to be signed, and who is current in it.
     * @param  HookAnnouncer  $hooks  Announces a check-in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  Completions  $completions  Clears a mark of completion whose last check-in is removed.
     * @param  CheckInCredentialTypeColumn  $credentialType  Whether a check-in keeps the type of code scanned yet.
     * @param  CheckInGuestsPresentColumn  $guestsPresent  Whether a check-in keeps how many guests came yet.
     * @param  EarlyStarts  $early  How early a check-in is taken.
     * @param  Dispatcher  $jobs  Pushes the settling of a no-show's ladder after attendance is submitted.
     * @param  KeyColumns  $keyColumns  The pair of columns that keeps who checked a person in.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventDays $days,
        private RegistrationChecks $checks,
        private HookAnnouncer $hooks,
        private CursorPager $pager,
        private Completions $completions,
        private CheckInCredentialTypeColumn $credentialType,
        private CheckInGuestsPresentColumn $guestsPresent,
        private EarlyStarts $early,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Check a registration in at a meeting.
     *
     * A registration that arrived at that meeting already and waits to sign is judged again: where the person
     * is now current in everything the event asks, because what it asks shrank or they signed, its row is
     * checked in now and announced, its arrival, lateness and guests as recorded, and answered as a first
     * check-in is, and records this call's actor as who checked them in.
     *
     * @param  Event  $event  The event the path names.
     * @param  Registration  $registration  The registration.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $asManager  Whether the caller manages events, and so changes marks after submission.
     * @param  ActedBy  $by  Who checks them in: a person, or an integration key that called alone.
     * @param  ?AccessCredentialType  $scanned  The type of code scanned to check them in; null for a tap on their name.
     * @param  bool  $allowEarly  Whether a check-in earlier than the organization's minutes before the meeting is taken.
     * @return EventCheckIn|Refusal A refusal: `eventCanceled`; `attendanceSubmitted`; `tooEarly`;
     *                              `registrationNotValid` saying which; `alreadyCheckedIn`, the check-in
     *                              found by {@see at()}, for one checked in already or still waiting to sign.
     */
    public function checkIn(Event $event, Registration $registration, EventMeeting $meeting, bool $late, bool $asManager, ActedBy $by, ?AccessCredentialType $scanned = null, bool $allowEarly = false): EventCheckIn|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $registration, $meeting, $late, $asManager, $by, $scanned, $allowEarly): EventCheckIn|Refusal {
            $event = self::lockedEvent($event->id);
            $locked = $this->locked($registration);
            $meeting = self::meetingNow($meeting);
            if ($meeting instanceof Refusal) {
                return $meeting;
            }
            $refusal = $this->refusal($event, $locked, $meeting, $asManager, $allowEarly);
            if ($refusal !== null) {
                return $refusal->code === RefusalCode::AlreadyCheckedIn ? ($this->released($event, $locked, $meeting, $by) ?? $refusal) : $refusal;
            }
            $now = $this->days->now();
            $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
            $checkIn = new EventCheckIn([
                'event_registration_id' => $locked->id,
                'event_meeting_id' => $meeting->id,
                'arrived_at' => $now,
                'checked_in_at' => $this->checks->signedAll($event, $person) ? $now : null,
                'late' => $late,
                'left_early' => false,
                // While the column's migration is pending, a check-in is kept without the type scanned.
                ...($this->credentialType->isThere() ? ['credential_type' => $scanned] : []),
                // While the column's migration is pending, every guest is counted as present.
                ...($this->guestsPresent->isThere() ? ['guests_present' => $locked->guest_count] : []),
                ...$this->keyColumns->columns($by, 'event_check_ins', 'checked_in'),
            ]);
            $checkIn->save();
            foreach (EventNoShow::query()->where('event_registration_id', $locked->id)->where('event_meeting_id', $meeting->id)->get()->all() as $noShow) {
                $noShow->delete();
            }
            if ($checkIn->checked_in_at !== null) {
                $this->announce($checkIn, $locked, $event, $meeting);
            }
            if ($event->attendance_submitted_at !== null) {
                $this->jobs->dispatch(new SettleNoShows($event->public_id, $locked->public_id));
            }

            return $checkIn;
        });
    }

    /**
     * Check in a registration's row at a meeting that waits to sign, where its person is now current in
     * everything the event asks, inside the check-in's transaction: the row is taken for update after the
     * event's row and the registration's, the order every change keeps, and is announced as a signature's
     * check-in is ({@see followSignature()}). The second caller is recorded as who checked them in.
     *
     * @param  Event  $event  The event, its row held.
     * @param  Registration  $registration  The registration, locked.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  ActedBy  $by  Who checks them in now.
     * @return ?EventCheckIn The row checked in; null where none waits or the person is still not current.
     */
    private function released(Event $event, Registration $registration, EventMeeting $meeting, ActedBy $by): ?EventCheckIn
    {
        $waiting = EventCheckIn::query()->where('event_registration_id', $registration->id)->where('event_meeting_id', $meeting->id)->whereNull('checked_in_at')->lockForUpdate()->first();
        if ($waiting === null || ! $this->checks->signedAll($event, Person::query()->whereKey($registration->person_id)->firstOrFail())) {
            return null;
        }
        $waiting->checked_in_at = CarbonImmutable::instance($this->days->now());
        $waiting->fill($this->keyColumns->columns($by, 'event_check_ins', 'checked_in'));
        $waiting->save();
        $this->announce($waiting, $registration, $event, $meeting);
        if ($event->attendance_submitted_at !== null) {
            $this->jobs->dispatch(new SettleNoShows($event->public_id, $registration->public_id));
        }

        return $waiting;
    }

    /**
     * Change whether a person checked in came late or left early, and how many of their guests came. While
     * the migration of the guests' column is pending, how many came is left, every guest counted as present.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     * @param  ?bool  $late  Whether they came late; null to leave it.
     * @param  ?bool  $leftEarly  Whether they left early; null to leave it.
     * @param  ?int  $guestsPresent  How many of the registration's guests came, 0 or more; null to leave it.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return EventCheckIn|Refusal A refusal: `attendanceSubmitted`; `invalidArgument` naming `guestsPresent` for
     *                              more guests than the registration brings.
     */
    public function change(EventCheckIn $checkIn, ?bool $late, ?bool $leftEarly, ?int $guestsPresent, bool $asManager): EventCheckIn|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkIn, $late, $leftEarly, $guestsPresent, $asManager): EventCheckIn|Refusal {
            $event = self::lockedEvent($checkIn->instructedEventKey());
            $registration = $this->locked($this->registrationOf($checkIn));
            $stored = EventCheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->firstOrFail();
            $submitted = self::submittedRefusal($event, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            if ($guestsPresent !== null && $guestsPresent > $registration->guest_count) {
                $most = $registration->guest_count === 1 ? 'one guest' : $registration->guest_count.' guests';

                return new Refusal(
                    RefusalCode::InvalidArgument,
                    $registration->guest_count === 0 ? 'This registration brings no guests.' : 'This registration brings '.$most.', so no more than that came.',
                    'guestsPresent is at most the registration\'s guestCount.',
                    ['guestsPresent' => 'At most '.$registration->guest_count.'.'],
                );
            }
            $stored->fill(array_filter([
                'late' => $late,
                'left_early' => $leftEarly,
                'guests_present' => $this->guestsPresent->isThere() ? $guestsPresent : null,
            ], static fn (bool|int|null $value): bool => $value !== null));
            if ($stored->isDirty()) {
                $stored->save();
            }

            return $stored;
        });
    }

    /**
     * Remove a check-in, which a second tap does. Each signature request made for it ends in the same
     * transaction (docs/design.md AGR-6): it is kept, through the audit path, run out now where it had not,
     * and no longer names the check-in, so a code or a link already sent no longer works. The requests are
     * taken first, in the order a signature through one takes its rows: the request, then the event and the
     * registration.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return true|Refusal A refusal: `attendanceSubmitted`.
     */
    public function remove(EventCheckIn $checkIn, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkIn, $asManager): true|Refusal {
            SignatureRequest::query()->where('event_check_in_id', $checkIn->id)->orderBy('id')->lockForUpdate()->get();
            $event = self::lockedEvent($checkIn->instructedEventKey());
            $registration = $this->locked($this->registrationOf($checkIn));
            $stored = EventCheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->first();
            if ($stored === null) {
                return true;
            }
            $submitted = self::submittedRefusal($event, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            $now = CarbonImmutable::instance($this->days->now());
            foreach (SignatureRequest::query()->where('event_check_in_id', $stored->id)->orderBy('id')->lockForUpdate()->get()->all() as $request) {
                $request->event_check_in_id = null;
                if ($request->expires_at > $now) {
                    $request->expires_at = $now;
                }
                $request->save();
            }
            $stored->delete();
            if (! EventCheckIn::query()->where('event_registration_id', $registration->id)->whereNotNull('checked_in_at')->exists()) {
                $this->completions->unmark($registration);
            }
            if ($event->attendance_submitted_at !== null) {
                $this->jobs->dispatch(new SettleNoShows($event->public_id, $registration->public_id));
            }

            return true;
        });
    }

    /**
     * Mark a registration a no-show at a meeting; a repeat leaves it as it stands.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  EventMeeting  $meeting  The meeting the path names.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return true|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid`; `alreadyCheckedIn`.
     */
    public function markNoShow(Registration $registration, EventMeeting $meeting, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $meeting, $asManager): true|Refusal {
            $event = self::lockedEvent($registration->event_id);
            $locked = $this->locked($registration);
            $meeting = self::meetingNow($meeting);
            $refusal = $meeting instanceof Refusal ? $meeting : $this->refusal($event, $locked, $meeting, $asManager, null);
            if ($refusal !== null) {
                return $refusal;
            }
            if (! EventNoShow::query()->where('event_registration_id', $locked->id)->where('event_meeting_id', $meeting->id)->exists()) {
                (new EventNoShow(['event_registration_id' => $locked->id, 'event_meeting_id' => $meeting->id]))->save();
            }

            return true;
        });
    }

    /**
     * Clear a registration's no-show mark at a meeting; one not marked is left as it stands.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  EventMeeting  $meeting  The meeting the path names.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return true|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid` for a meeting of another event.
     */
    public function clearNoShow(Registration $registration, EventMeeting $meeting, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $meeting, $asManager): true|Refusal {
            $event = self::lockedEvent($registration->event_id);
            $locked = $this->locked($registration);
            $submitted = self::submittedRefusal($event, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            if ($meeting->event_id !== $event->id) {
                return self::notValid('That meeting is not one of this class.');
            }
            foreach (EventNoShow::query()->where('event_registration_id', $locked->id)->where('event_meeting_id', $meeting->id)->get()->all() as $noShow) {
                $noShow->delete();
            }

            return true;
        });
    }

    /**
     * Check in each of a person's rows that waited on what its event asks to be signed, now that they are
     * current in every one of it: the agreements part's signing, heard through its hook. Each keeps who made
     * the row as who checked them in. A row of an event canceled or whose attendance is
     * submitted, and a row of a registration not confirmed, is left as it is. Each is announced. The rows are taken in the order every change keeps: the events
     * for share, then the registrations, then the check-ins, each by its key.
     *
     * @param  Person  $person  The person who signed.
     * @return int How many rows were checked in.
     */
    public function followSignature(Person $person): int
    {
        return $this->connections->connection()->transaction(function () use ($person): int {
            $waitingOf = Registration::query()->where('person_id', $person->id)->whereIn('id', EventCheckIn::query()->whereNull('checked_in_at')->select('event_registration_id'));
            $events = Event::query()->whereIn('id', (clone $waitingOf)->select('event_id'))->orderBy('id')->sharedLock()->get()->keyBy('id')->all();
            $registrations = $waitingOf->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
            $waiting = $registrations === [] ? [] : EventCheckIn::query()->whereIn('event_registration_id', array_keys($registrations))->whereNull('checked_in_at')->orderBy('id')->lockForUpdate()->get()->all();
            $done = 0;
            foreach ($waiting as $checkIn) {
                $registration = $registrations[$checkIn->event_registration_id];
                $event = $events[$registration->event_id] ?? throw new \LogicException('A registration names an event on file.');
                if ($event->attendance_submitted_at !== null || $event->canceled_at !== null || self::unconfirmed($registration) !== null || ! $this->checks->signedAll($event, $person)) {
                    continue;
                }
                $checkIn->checked_in_at = CarbonImmutable::instance($this->days->now());
                $checkIn->save();
                $this->announce($checkIn, $registration, $event, EventMeeting::query()->whereKey($checkIn->event_meeting_id)->firstOrFail());
                $done++;
            }

            return $done;
        });
    }

    /**
     * One page of an event's check-ins, newest first, waiting to sign or not, of the registrations
     * the caller is given: the others are left out before the page is cut, so neither a count nor an empty
     * page tells of them.
     *
     * @param  Event  $event  The event.
     * @param  ?EventMeeting  $meeting  Only those at this meeting; null for every meeting.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Registration>): list<Registration>  $shown  Of the registrations checked in at the event, those the page may show.
     * @return Page<EventCheckIn>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Event $event, ?EventMeeting $meeting, PageRequest $page, \Closure $shown): Page|Refusal
    {
        $query = EventCheckIn::query()->whereIn('event_meeting_id', EventMeeting::query()->where('event_id', $event->id)->select('id'))->orderByDesc('id');
        if ($meeting !== null) {
            $query->where('event_meeting_id', $meeting->id);
        }
        $checkedIn = array_values(Registration::query()->whereIn('id', (clone $query)->reorder()->select('event_registration_id'))->orderBy('id')->get()->all());
        $query->whereIn('event_registration_id', array_map(static fn (Registration $registration): int => $registration->id, $shown($checkedIn)));

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<EventCheckIn>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A meeting by its id, of one event where one is given.
     *
     * @param  string  $publicId  The meeting's id.
     * @param  ?Event  $of  The event it must be of; null for any.
     */
    public function meeting(string $publicId, ?Event $of = null): ?EventMeeting
    {
        $query = EventMeeting::query()->where('public_id', $publicId);
        if ($of !== null) {
            $query->where('event_id', $of->id);
        }

        return $query->first();
    }

    /**
     * The event a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    public function eventOfRegistration(Registration $registration): Event
    {
        return Event::query()->whereKey($registration->event_id)->firstOrFail();
    }

    /**
     * A registration as it now stands.
     *
     * @param  Registration  $registration  The registration.
     */
    public function fresh(Registration $registration): Registration
    {
        return Registration::query()->whereKey($registration->id)->firstOrFail();
    }

    /**
     * The check-in of a registration at a meeting, waiting to sign or not.
     *
     * @param  Registration  $registration  The registration.
     * @param  EventMeeting  $meeting  The meeting.
     */
    public function at(Registration $registration, EventMeeting $meeting): ?EventCheckIn
    {
        return EventCheckIn::query()->where('event_registration_id', $registration->id)->where('event_meeting_id', $meeting->id)->first();
    }

    /**
     * The refusal of the act submitted attendance shuts, where the caller does not manage events.
     *
     * @param  Event  $event  The event.
     * @param  bool  $asManager  Whether the caller manages events.
     */
    public static function submittedRefusal(Event $event, bool $asManager): ?Refusal
    {
        return $event->attendance_submitted_at !== null && ! $asManager ? self::submitted() : null;
    }

    /**
     * The refusal of a mark once the class's attendance is submitted, to a caller who does not manage events: the
     * one sentence, which the practice class answers too (docs/design.md EVT-48).
     */
    public static function submitted(): Refusal
    {
        return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this class is submitted, so its marks are changed no more. An admin who manages events can change them.', 'The event\'s attendance is submitted.');
    }

    /**
     * A refusal that the registration is not one to check in or mark.
     *
     * @param  string  $why  Which, in the person's words.
     */
    public static function notValid(string $why): Refusal
    {
        return new Refusal(RefusalCode::RegistrationNotValid, $why, $why);
    }

    /**
     * The refusal of a registration that is not confirmed, which nothing at a check-in acts on: canceled,
     * or waiting or not paid yet; null for a confirmed one.
     *
     * @param  Registration  $registration  The registration, as it now stands.
     */
    public static function unconfirmed(Registration $registration): ?Refusal
    {
        return match ($registration->state()) {
            RegistrationState::Confirmed => null,
            RegistrationState::Canceled => self::notValid(self::CANCELED),
            default => self::notValid('That registration is not confirmed: it is waiting or not paid yet.'),
        };
    }

    /**
     * The first refusal of a check-in, or of a no-show mark, of a registration at a meeting. A check-in is
     * taken by how early it is ({@see EarlyStarts}); a no-show mark from the start of the meeting's day.
     *
     * @param  Event  $event  The event.
     * @param  Registration  $registration  The registration, locked.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  bool  $asManager  Whether the caller manages events.
     * @param  ?bool  $allowEarly  For a check-in, which a canceled event refuses, whether an early one is
     *                             taken; null for a no-show mark.
     */
    private function refusal(Event $event, Registration $registration, EventMeeting $meeting, bool $asManager, ?bool $allowEarly): ?Refusal
    {
        $checkingIn = $allowEarly !== null;
        if ($checkingIn && $event->canceled_at !== null) {
            return EventRepository::canceled();
        }
        $submitted = self::submittedRefusal($event, $asManager);
        if ($submitted !== null) {
            return $submitted;
        }
        $refusal = match (true) {
            $registration->event_id !== $event->id => self::notValid('That registration is for another event.'),
            $meeting->event_id !== $event->id => self::notValid('That meeting is not one of this class.'),
            $registration->state() !== RegistrationState::Confirmed => self::unconfirmed($registration),
            $allowEarly !== null => $this->early->checkInRefusal($meeting, $allowEarly),
            $this->days->dayOf($this->days->now()) < $this->days->dayOf($meeting->starts_at) => self::notValid('You can\'t check people in before the day of the class. This class is on '.$this->days->local($meeting->starts_at)->format('l, F j').'.'),
            default => null,
        };
        if ($refusal !== null) {
            return $refusal;
        }
        $found = $this->at($registration, $meeting);

        return $found === null ? null : self::already($found->checked_in_at === null ? null : $this->days->local($found->checked_in_at));
    }

    /**
     * The refusal of a second check-in of a person at a meeting, by the time they were checked in, where the
     * organization is, or as arrived and waiting to sign: the one sentence, which the practice class answers too
     * (docs/design.md EVT-48). The answer carries the check-in beside it.
     *
     * @param  ?\DateTimeImmutable  $checkedInAt  When they were checked in, where the organization is; null for a person who arrived and waits to sign.
     */
    public static function already(?\DateTimeImmutable $checkedInAt): Refusal
    {
        return new Refusal(
            RefusalCode::AlreadyCheckedIn,
            $checkedInAt === null ? 'This person has arrived already, and is checked in once they sign.' : 'This person is checked in already, at '.$checkedInAt->format('g:i a').'.',
            'The registration is checked in at that meeting already.',
        );
    }

    /**
     * Take an event's row for share, as it now stands: the first row every mark takes, so it waits for a
     * submission of attendance under way, and a submission for it.
     *
     * @param  int  $eventKey  The event's row key.
     */
    public static function lockedEvent(int $eventKey): Event
    {
        return Event::query()->whereKey($eventKey)->sharedLock()->firstOrFail();
    }

    /**
     * A meeting as it stands now that the event's row is held, read again so that a mark that waited for
     * a change of the event's meetings judges and writes the meeting as it was left: a meeting removed
     * meanwhile is refused, and one moved is judged by its new day.
     *
     * @param  EventMeeting  $meeting  The meeting as it was read before.
     * @return EventMeeting|Refusal A refusal with code `registrationNotValid` for a meeting gone.
     */
    private static function meetingNow(EventMeeting $meeting): EventMeeting|Refusal
    {
        return EventMeeting::query()->whereKey($meeting->id)->first() ?? self::notValid('That meeting is no longer one of this class.');
    }

    /**
     * Take a registration's row for update, as it now stands.
     *
     * @param  Registration  $registration  The registration.
     */
    private function locked(Registration $registration): Registration
    {
        return Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The registration a check-in is of.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     */
    public function registrationOf(EventCheckIn $checkIn): Registration
    {
        return Registration::query()->whereKey($checkIn->event_registration_id)->firstOrFail();
    }

    /**
     * The event a check-in is of.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     */
    public function eventOf(EventCheckIn $checkIn): Event
    {
        return Event::query()->whereKey($checkIn->instructedEventKey())->firstOrFail();
    }

    /**
     * Announce that a person was checked in.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     * @param  Registration  $registration  Its registration.
     * @param  Event  $event  Its event.
     * @param  EventMeeting  $meeting  Its meeting.
     */
    private function announce(EventCheckIn $checkIn, Registration $registration, Event $event, EventMeeting $meeting): void
    {
        $this->hooks->announce(HookName::RegistrationCheckedIn, [
            'eventRegistrationId' => $registration->public_id,
            'eventId' => $event->public_id,
            'personId' => (string) Person::query()->whereKey($registration->person_id)->value('public_id'),
            'meetingId' => $meeting->public_id,
            'eventCheckInId' => $checkIn->public_id,
        ]);
    }
}
