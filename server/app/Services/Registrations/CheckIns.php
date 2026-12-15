<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\HookAnnouncer;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\RegistrationState;
use App\Jobs\NoShows\SettleNoShows;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\NoShow;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\EarlyStarts;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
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
 * The check-ins and the no-shows of a class (docs/design.md EVT-9, AGR-6): the one writer of
 * {@see CheckIn} and {@see NoShow} rows. A registration confirmed for the session is checked in once, from the organization's minutes before it starts, or earlier where the
 * caller confirms it ({@see EarlyStarts}); a person not current in everything the session asks to be signed,
 * the agreements its place requires and each its program asks ({@see RegistrationChecks::askedOf()}), is
 * marked as arrived, and is checked in the moment the last of them is current, or at a second check-in
 * once what the session asks no longer holds them. Whether they came late or left early is a
 * mark of the check-in, and so is how many of the registration's guests came: a guest is never checked in
 * alone, and a check-in starts with every guest the registration brings. A check-in records who made it, a
 * person or an integration key that called alone, written by the call that makes the row and by a second
 * check-in that checks in a person who waited; a check-in their signing completes keeps who made the row. A person not come is marked a no-show, and a check-in clears the mark, so the two are never both there. Removing a registration's last check-in clears its
 * mark of completion, which needs one for as long as it stands. Every change takes its rows in one order:
 * the session's row for share, then the registration's for update, then the check-in's, so two at once take
 * turns, a change and the submission of attendance, which takes the session's row for update, never pass
 * each other, and each reads whether attendance is submitted once it holds the session's row. Once it is
 * submitted only an admin who manages sessions changes any of them, and a check-in made or removed then
 * pushes the settling of that registration's no-show ladder (EVT-21). `registration.checkedIn` is
 * announced when a person is checked in.
 */
final readonly class CheckIns
{
    /** The words of a check-in or a mark of a registration that was canceled, which the practice session answers too (docs/design.md EVT-48). */
    public const string CANCELED = 'That registration was canceled.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The moment now and the organization's days.
     * @param  RegistrationChecks  $checks  What a session asks to be signed, and who is current in it.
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
        private SessionDays $days,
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
     * Check a registration in.
     *
     * A registration that arrived already and waits to sign is judged again: where the person
     * is now current in everything the session asks, because what it asks shrank or they signed, its row is
     * checked in now and announced, its arrival, lateness and guests as recorded, and answered as a first
     * check-in is, and records this call's actor as who checked them in.
     *
     * @param  Session  $session  The session the path names.
     * @param  Registration  $registration  The registration.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $asManager  Whether the caller manages sessions, and so changes marks after submission.
     * @param  ActedBy  $by  Who checks them in: a person, or an integration key that called alone.
     * @param  ?AccessCredentialType  $scanned  The type of code scanned to check them in; null for a tap on their name.
     * @param  bool  $allowEarly  Whether a check-in earlier than the organization's minutes before the session starts is taken.
     * @return CheckIn|Refusal A refusal: `sessionCanceled`; `attendanceSubmitted`; `tooEarly`;
     *                         `registrationNotValid` saying which; `alreadyCheckedIn`, the check-in
     *                         found by {@see at()}, for one checked in already or still waiting to sign.
     */
    public function checkIn(Session $session, Registration $registration, bool $late, bool $asManager, ActedBy $by, ?AccessCredentialType $scanned = null, bool $allowEarly = false): CheckIn|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $registration, $late, $asManager, $by, $scanned, $allowEarly): CheckIn|Refusal {
            $session = self::lockedSession($session->id);
            $locked = $this->locked($registration);
            $refusal = $this->refusal($session, $locked, $asManager, $allowEarly);
            if ($refusal !== null) {
                return $refusal->code === RefusalCode::AlreadyCheckedIn ? ($this->released($session, $locked, $by) ?? $refusal) : $refusal;
            }
            $now = $this->days->now();
            $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
            $checkIn = new CheckIn([
                'registration_id' => $locked->id,
                'arrived_at' => $now,
                'checked_in_at' => $this->checks->signedAll($session, $person) ? $now : null,
                'late' => $late,
                'left_early' => false,
                // While the column's migration is pending, a check-in is kept without the type scanned.
                ...($this->credentialType->isThere() ? ['credential_type' => $scanned] : []),
                // While the column's migration is pending, every guest is counted as present.
                ...($this->guestsPresent->isThere() ? ['guests_present' => $locked->guest_count] : []),
                ...$this->keyColumns->columns($by, 'check_ins', 'checked_in'),
            ]);
            $checkIn->save();
            foreach (NoShow::query()->where('registration_id', $locked->id)->get()->all() as $noShow) {
                $noShow->delete();
            }
            if ($checkIn->checked_in_at !== null) {
                $this->announce($checkIn, $locked, $session);
            }
            if ($session->attendance_submitted_at !== null) {
                $this->jobs->dispatch(new SettleNoShows($session->public_id, $locked->public_id));
            }

            return $checkIn;
        });
    }

    /**
     * Check in a registration's row that waits to sign, where its person is now current in
     * everything the session asks, inside the check-in's transaction: the row is taken for update after the
     * session's row and the registration's, the order every change keeps, and is announced as a signature's
     * check-in is ({@see followSignature()}). The second caller is recorded as who checked them in.
     *
     * @param  Session  $session  The session, its row held.
     * @param  Registration  $registration  The registration, locked.
     * @param  ActedBy  $by  Who checks them in now.
     * @return ?CheckIn The row checked in; null where none waits or the person is still not current.
     */
    private function released(Session $session, Registration $registration, ActedBy $by): ?CheckIn
    {
        $waiting = CheckIn::query()->where('registration_id', $registration->id)->whereNull('checked_in_at')->lockForUpdate()->first();
        if ($waiting === null || ! $this->checks->signedAll($session, Person::query()->whereKey($registration->person_id)->firstOrFail())) {
            return null;
        }
        $waiting->checked_in_at = CarbonImmutable::instance($this->days->now());
        $waiting->fill($this->keyColumns->columns($by, 'check_ins', 'checked_in'));
        $waiting->save();
        $this->announce($waiting, $registration, $session);
        if ($session->attendance_submitted_at !== null) {
            $this->jobs->dispatch(new SettleNoShows($session->public_id, $registration->public_id));
        }

        return $waiting;
    }

    /**
     * Change whether a person checked in came late or left early, and how many of their guests came. While
     * the migration of the guests' column is pending, how many came is left, every guest counted as present.
     *
     * @param  CheckIn  $checkIn  The check-in.
     * @param  ?bool  $late  Whether they came late; null to leave it.
     * @param  ?bool  $leftEarly  Whether they left early; null to leave it.
     * @param  ?int  $guestsPresent  How many of the registration's guests came, 0 or more; null to leave it.
     * @param  bool  $asManager  Whether the caller manages sessions.
     * @return CheckIn|Refusal A refusal: `attendanceSubmitted`; `invalidArgument` naming `guestsPresent` for
     *                         more guests than the registration brings.
     */
    public function change(CheckIn $checkIn, ?bool $late, ?bool $leftEarly, ?int $guestsPresent, bool $asManager): CheckIn|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkIn, $late, $leftEarly, $guestsPresent, $asManager): CheckIn|Refusal {
            $session = self::lockedSession($checkIn->instructedSessionKey());
            $registration = $this->locked($this->registrationOf($checkIn));
            $stored = CheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->firstOrFail();
            $submitted = self::submittedRefusal($session, $asManager);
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
     * taken first, in the order a signature through one takes its rows: the request, then the session and the
     * registration.
     *
     * @param  CheckIn  $checkIn  The check-in.
     * @param  bool  $asManager  Whether the caller manages sessions.
     * @return true|Refusal A refusal: `attendanceSubmitted`.
     */
    public function remove(CheckIn $checkIn, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkIn, $asManager): true|Refusal {
            SignatureRequest::query()->where('check_in_id', $checkIn->id)->orderBy('id')->lockForUpdate()->get();
            $session = self::lockedSession($checkIn->instructedSessionKey());
            $registration = $this->locked($this->registrationOf($checkIn));
            $stored = CheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->first();
            if ($stored === null) {
                return true;
            }
            $submitted = self::submittedRefusal($session, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            $now = CarbonImmutable::instance($this->days->now());
            foreach (SignatureRequest::query()->where('check_in_id', $stored->id)->orderBy('id')->lockForUpdate()->get()->all() as $request) {
                $request->check_in_id = null;
                if ($request->expires_at > $now) {
                    $request->expires_at = $now;
                }
                $request->save();
            }
            $stored->delete();
            if (! CheckIn::query()->where('registration_id', $registration->id)->whereNotNull('checked_in_at')->exists()) {
                $this->completions->unmark($registration);
            }
            if ($session->attendance_submitted_at !== null) {
                $this->jobs->dispatch(new SettleNoShows($session->public_id, $registration->public_id));
            }

            return true;
        });
    }

    /**
     * Mark a registration a no-show; a repeat leaves it as it stands.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  bool  $asManager  Whether the caller manages sessions.
     * @return true|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid`; `alreadyCheckedIn`.
     */
    public function markNoShow(Registration $registration, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $asManager): true|Refusal {
            $session = self::lockedSession($registration->session_id);
            $locked = $this->locked($registration);
            $refusal = $this->refusal($session, $locked, $asManager, null);
            if ($refusal !== null) {
                return $refusal;
            }
            if (! NoShow::query()->where('registration_id', $locked->id)->exists()) {
                (new NoShow(['registration_id' => $locked->id]))->save();
            }

            return true;
        });
    }

    /**
     * Clear a registration's no-show mark; one not marked is left as it stands.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  bool  $asManager  Whether the caller manages sessions.
     * @return true|Refusal A refusal: `attendanceSubmitted`.
     */
    public function clearNoShow(Registration $registration, bool $asManager): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $asManager): true|Refusal {
            $session = self::lockedSession($registration->session_id);
            $locked = $this->locked($registration);
            $submitted = self::submittedRefusal($session, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            foreach (NoShow::query()->where('registration_id', $locked->id)->get()->all() as $noShow) {
                $noShow->delete();
            }

            return true;
        });
    }

    /**
     * Check in each of a person's rows that waited on what its session asks to be signed, now that they are
     * current in every one of it: the agreements part's signing, heard through its hook. Each keeps who made
     * the row as who checked them in. A row of a session canceled or whose attendance is
     * submitted, and a row of a registration not confirmed, is left as it is. Each is announced. The rows are taken in the order every change keeps: the sessions
     * for share, then the registrations, then the check-ins, each by its key.
     *
     * @param  Person  $person  The person who signed.
     * @return int How many rows were checked in.
     */
    public function followSignature(Person $person): int
    {
        return $this->connections->connection()->transaction(function () use ($person): int {
            $waitingOf = Registration::query()->where('person_id', $person->id)->whereIn('id', CheckIn::query()->whereNull('checked_in_at')->select('registration_id'));
            $sessions = Session::query()->whereIn('id', (clone $waitingOf)->select('session_id'))->orderBy('id')->sharedLock()->get()->keyBy('id')->all();
            $registrations = $waitingOf->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
            $waiting = $registrations === [] ? [] : CheckIn::query()->whereIn('registration_id', array_keys($registrations))->whereNull('checked_in_at')->orderBy('id')->lockForUpdate()->get()->all();
            $done = 0;
            foreach ($waiting as $checkIn) {
                $registration = $registrations[$checkIn->registration_id];
                $session = $sessions[$registration->session_id] ?? throw new \LogicException('A registration names an event on file.');
                if ($session->attendance_submitted_at !== null || $session->canceled_at !== null || self::unconfirmed($registration) !== null || ! $this->checks->signedAll($session, $person)) {
                    continue;
                }
                $checkIn->checked_in_at = CarbonImmutable::instance($this->days->now());
                $checkIn->save();
                $this->announce($checkIn, $registration, $session);
                $done++;
            }

            return $done;
        });
    }

    /**
     * One page of a session's check-ins, newest first, waiting to sign or not, of the registrations
     * the caller is given: the others are left out before the page is cut, so neither a count nor an empty
     * page tells of them.
     *
     * @param  Session  $session  The session.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Registration>): list<Registration>  $shown  Of the registrations checked in at the session, those the page may show.
     * @return Page<CheckIn>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page, \Closure $shown): Page|Refusal
    {
        $query = CheckIn::query()->whereIn('registration_id', Registration::query()->where('session_id', $session->id)->select('id'))->orderByDesc('id');
        $checkedIn = array_values(Registration::query()->whereIn('id', (clone $query)->reorder()->select('registration_id'))->orderBy('id')->get()->all());
        $query->whereIn('registration_id', array_map(static fn (Registration $registration): int => $registration->id, $shown($checkedIn)));

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<CheckIn>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The session a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    public function sessionOfRegistration(Registration $registration): Session
    {
        return Session::query()->whereKey($registration->session_id)->firstOrFail();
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
     * The check-in of a registration, waiting to sign or not.
     *
     * @param  Registration  $registration  The registration.
     */
    public function at(Registration $registration): ?CheckIn
    {
        return CheckIn::query()->where('registration_id', $registration->id)->first();
    }

    /**
     * The refusal of the act submitted attendance shuts, where the caller does not manage sessions.
     *
     * @param  Session  $session  The session.
     * @param  bool  $asManager  Whether the caller manages sessions.
     */
    public static function submittedRefusal(Session $session, bool $asManager): ?Refusal
    {
        return $session->attendance_submitted_at !== null && ! $asManager ? self::submitted() : null;
    }

    /**
     * The refusal of a mark once the session's attendance is submitted, to a caller who does not manage events: the
     * one sentence, which the practice session answers too (docs/design.md EVT-48).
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
     * The first refusal of a check-in, or of a no-show mark, of a registration. A check-in is taken by how
     * early it is ({@see EarlyStarts}); a no-show mark from the start of the session's day.
     *
     * @param  Session  $session  The session.
     * @param  Registration  $registration  The registration, locked.
     * @param  bool  $asManager  Whether the caller manages sessions.
     * @param  ?bool  $allowEarly  For a check-in, which a canceled session refuses, whether an early one is
     *                             taken; null for a no-show mark.
     */
    private function refusal(Session $session, Registration $registration, bool $asManager, ?bool $allowEarly): ?Refusal
    {
        $checkingIn = $allowEarly !== null;
        if ($checkingIn && $session->canceled_at !== null) {
            return SessionRepository::canceled();
        }
        $submitted = self::submittedRefusal($session, $asManager);
        if ($submitted !== null) {
            return $submitted;
        }
        $refusal = match (true) {
            $registration->session_id !== $session->id => self::notValid('That registration is for another event.'),
            $registration->state() !== RegistrationState::Confirmed => self::unconfirmed($registration),
            $allowEarly !== null => $this->early->checkInRefusal($session, $allowEarly),
            $this->days->dayOf($this->days->now()) < $this->days->dayOf($session->starts_at) => self::notValid('You can\'t check people in before the day of the class. This class is on '.$this->days->local($session->starts_at)->format('l, F j').'.'),
            default => null,
        };
        if ($refusal !== null) {
            return $refusal;
        }
        $found = $this->at($registration);

        return $found === null ? null : self::already($found->checked_in_at === null ? null : $this->days->local($found->checked_in_at));
    }

    /**
     * The refusal of a second check-in of a person, by the time they were checked in, where the
     * organization is, or as arrived and waiting to sign: the one sentence, which the practice session answers too
     * (docs/design.md EVT-48). The answer carries the check-in beside it.
     *
     * @param  ?\DateTimeImmutable  $checkedInAt  When they were checked in, where the organization is; null for a person who arrived and waits to sign.
     */
    public static function already(?\DateTimeImmutable $checkedInAt): Refusal
    {
        return new Refusal(
            RefusalCode::AlreadyCheckedIn,
            $checkedInAt === null ? 'This person has arrived already, and is checked in once they sign.' : 'This person is checked in already, at '.$checkedInAt->format('g:i a').'.',
            'The registration is checked in already.',
        );
    }

    /**
     * Take a session's row for share, as it now stands: the first row every mark takes, so it waits for a
     * submission of attendance under way, and a submission for it.
     *
     * @param  int  $sessionKey  The session's row key.
     */
    public static function lockedSession(int $sessionKey): Session
    {
        return Session::query()->whereKey($sessionKey)->sharedLock()->firstOrFail();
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
     * @param  CheckIn  $checkIn  The check-in.
     */
    public function registrationOf(CheckIn $checkIn): Registration
    {
        return Registration::query()->whereKey($checkIn->registration_id)->firstOrFail();
    }

    /**
     * The session a check-in is of.
     *
     * @param  CheckIn  $checkIn  The check-in.
     */
    public function sessionOf(CheckIn $checkIn): Session
    {
        return Session::query()->whereKey($checkIn->instructedSessionKey())->firstOrFail();
    }

    /**
     * Announce that a person was checked in.
     *
     * @param  CheckIn  $checkIn  The check-in.
     * @param  Registration  $registration  Its registration.
     * @param  Session  $session  Its session.
     */
    private function announce(CheckIn $checkIn, Registration $registration, Session $session): void
    {
        $this->hooks->announce(HookName::RegistrationCheckedIn, [
            'registrationId' => $registration->public_id,
            'sessionId' => $session->public_id,
            'personId' => (string) Person::query()->whereKey($registration->person_id)->value('public_id'),
            'checkInId' => $checkIn->public_id,
        ]);
    }
}
