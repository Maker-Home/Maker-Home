<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\Sessions\Teaching;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\SessionChangeRequests\PendingChangeRequests;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\SessionSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who teaches each session (EVT-11, POR-12, CERT-11): the one writer and reader of
 * {@see SessionInstructor} rows. An admin who manages sessions sets them whole, eight at most, and an accepted
 * offer to teach adds one person, each read under the session's lock. A class's
 * instructors come from its program's list: a person named newly who is not on it is refused, and one named
 * already stays without being asked again, so a person taken off the program's list stays on the classes
 * they teach. A session of an event takes any person on record. Whether a person teaches now, and so
 * whether the relationship `instructor` holds, is worked out when it is asked, by one rule, and stored
 * nowhere.
 */
final readonly class SessionInstructors implements Teaching
{
    /** The most people who teach one session. */
    public const int MOST = 8;

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The moment now.
     * @param  ProgramInstructorList  $programInstructors  Who is on a program's list of instructors.
     * @param  ProgramRepository  $programs  The program's name, for a refusal.
     * @param  PendingChangeRequests  $changeRequests  Withdraws the request of a person taken off.
     * @param  SettingsReader  $settings  How many days after a session ends its instructors' reach ends.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionDays $days,
        private ProgramInstructorList $programInstructors,
        private ProgramRepository $programs,
        private PendingChangeRequests $changeRequests,
        private SettingsReader $settings,
    ) {}

    /**
     * Set who teaches a session, whole: each person named is given a row, each other's row is removed, and a
     * setting that changes nothing writes nothing. Each change is in the audit trail. A request to move or
     * cancel the class that a person taken off asked, and that waits, is withdrawn with it (EVT-11), and
     * nothing is sent for it.
     *
     * @param  Session  $session  The session.
     * @param  list<Person>  $people  Who teaches it from now, each once, eight at most, in the order sent.
     * @return true|Refusal A refusal with code `invalidArgument` naming `personIds` for more than eight people,
     *                      `sessionCanceled` for a canceled session, or
     *                      `notProgramInstructor` naming `personIds.N` for each person named newly on a class
     *                      who is not on its program's list of instructors.
     */
    public function set(Session $session, array $people): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $people): true|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            $wanted = array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people)));
            if (count($wanted) > self::MOST) {
                return StandardRefusals::invalidArgument(['personIds' => 'An event has at most '.self::MOST.' instructors.'], 'More than '.self::MOST.' people were named.');
            }
            $rows = SessionInstructor::query()->where('session_id', $locked->id)->orderBy('id')->get()->all();
            $had = array_values(array_map(static fn (SessionInstructor $row): int => $row->person_id, $rows));
            // Asked before anything is written, so a refusal leaves the session as it was.
            $refused = $this->notOnProgramList($locked, $people, $had);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $off = [];
            foreach ($rows as $row) {
                if (! in_array($row->person_id, $wanted, true)) {
                    $row->delete();
                    $off[] = $row->person_id;
                }
            }
            $this->changeRequests->withdrawAskedBy($locked, $off);
            foreach ($wanted as $key) {
                if (! in_array($key, $had, true)) {
                    (new SessionInstructor(['session_id' => $locked->id, 'person_id' => $key]))->save();
                }
            }

            return true;
        });
    }

    /**
     * Add one person to who teaches a session, beside those who teach it already, read under the session's
     * lock, so an addition and a setting made at the same moment each keep what the other wrote. Every
     * bound of {@see self::set()} holds: a person already on it is answered as added and nothing is
     * written, one named newly on a class must be on its program's list, eight at most, and a canceled session
     * is refused. Nobody is taken off, so no waiting request is withdrawn.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is added.
     * @return true|Refusal A refusal with code `invalidArgument` naming `personIds` where eight teach it already,
     *                      `sessionCanceled` for a canceled session, or `notProgramInstructor` naming
     *                      `personIds.0` for a person not on the class's program's list of instructors.
     */
    public function add(Session $session, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $person): true|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            $had = array_values(array_map(intval(...), SessionInstructor::query()->where('session_id', $locked->id)->pluck('person_id')->all()));
            if (in_array($person->id, $had, true)) {
                return true;
            }
            if (count($had) >= self::MOST) {
                return StandardRefusals::invalidArgument(['personIds' => 'An event has at most '.self::MOST.' instructors.'], 'More than '.self::MOST.' people would teach it.');
            }
            $refused = $this->notOnProgramList($locked, [$person], $had);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            (new SessionInstructor(['session_id' => $locked->id, 'person_id' => $person->id]))->save();

            return true;
        });
    }

    /**
     * Who the repeats of an event are taught by (EVT-15): those who teach it, and of a class only those
     * still on its program's list of instructors, since each repeat names them newly. Read in the open
     * transaction, under the session's lock its caller holds.
     *
     * @param  Session  $session  The session repeated.
     * @return list<int> The people's row keys, in the order they were named on it; empty for none.
     */
    public function carriedToRepeats(Session $session): array
    {
        $had = array_values(array_map(intval(...), SessionInstructor::query()->where('session_id', $session->id)->orderBy('id')->pluck('person_id')->all()));
        // A session's hosts are anyone on the roll; a class's are kept to its program's list (CERT-11).
        if ($had === [] || ! ($this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('A session names a program that is on record.'))->isClass()) {
            return $had;
        }
        $on = $this->programInstructors->listInstructors($session->program_id, $had);

        return array_values(array_filter($had, static fn (int $key): bool => in_array($key, $on, true)));
    }

    /**
     * Name people on sessions just made, in the open transaction: for the repeats of a session, with those
     * {@see self::carriedToRepeats()} gave. Each row is in the audit trail.
     *
     * @param  list<Session>  $sessions  The sessions made, none taught by anyone yet.
     * @param  list<int>  $personKeys  The people's row keys, each once.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function nameOnNew(array $sessions, array $personKeys): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('People are named on new events inside a transaction.');
        }
        foreach ($sessions as $session) {
            foreach ($personKeys as $key) {
                (new SessionInstructor(['session_id' => $session->id, 'person_id' => $key]))->save();
            }
        }
    }

    /**
     * The refusal of the people named newly on a class who are not on its program's list; null where there
     * are none, or where the session is of an event.
     *
     * @param  Session  $session  The session, locked.
     * @param  list<Person>  $people  Who is named, in the order sent.
     * @param  list<int>  $had  The row keys of those named on it already, who are not asked again.
     */
    private function notOnProgramList(Session $session, array $people, array $had): ?Refusal
    {
        $program = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('A session names a program on record.');
        // A session's hosts are anyone on the roll (EVT-11).
        if (! $program->isClass()) {
            return null;
        }
        $new = array_values(array_filter($people, static fn (Person $person): bool => ! in_array($person->id, $had, true)));
        if ($new === []) {
            return null;
        }
        $on = $this->programInstructors->listInstructors($session->program_id, array_map(static fn (Person $person): int => $person->id, $new));
        $fields = [];
        $names = [];
        foreach ($people as $index => $person) {
            if (! in_array($person->id, $had, true) && ! in_array($person->id, $on, true)) {
                $fields["personIds.{$index}"] = "Not an instructor of {$program->name}.";
                $names[] = $person->display_name;
            }
        }
        if ($names === []) {
            return null;
        }
        $last = array_pop($names);
        $message = $names === [] ? "{$last} is not an instructor of {$program->name}." : implode(', ', $names)." and {$last} are not instructors of {$program->name}.";

        return new Refusal(RefusalCode::NotProgramInstructor, $message, 'A person named newly is not on the list of instructors of the class\'s program.', $fields);
    }

    /**
     * Who teaches each of some sessions, by name, read in two statements for all of them.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<Person>> By the sessions' row keys; an empty list for one nobody teaches.
     */
    public function of(array $sessions): array
    {
        $taught = [];
        foreach ($sessions as $session) {
            $taught[$session->id] = [];
        }
        if ($taught === []) {
            return [];
        }
        $rows = SessionInstructor::query()->whereIn('session_id', array_keys($taught))->get()->all();
        if ($rows === []) {
            return $taught;
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (SessionInstructor $row): int => $row->person_id, $rows))))->orderBy('display_name')->orderBy('id')->get()->all() as $person) {
            $people[$person->id] = $person;
        }
        $byPerson = [];
        foreach ($rows as $row) {
            $byPerson[$row->session_id][] = $row->person_id;
        }
        foreach ($byPerson as $sessionKey => $keys) {
            $taught[$sessionKey] = array_values(array_filter($people, static fn (Person $person): bool => in_array($person->id, $keys, true)));
        }

        return $taught;
    }

    /**
     * The people named to teach a class of some programs, by the rule {@see namedOnClassesAt()} states. Read in one
     * statement.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The people's row keys, each once.
     */
    public function namedOnClassesOf(array $programKeys, \DateTimeImmutable $at): array
    {
        if ($programKeys === []) {
            return [];
        }
        $query = $this->namedOnClassesAt($at)->whereIn('sessions.program_id', $programKeys);

        return array_values(array_map(intval(...), $query->distinct()->orderBy('session_instructors.person_id')->pluck('session_instructors.person_id')->all()));
    }

    /**
     * The programs a person is named to teach a class of, by the rule {@see namedOnClassesAt()} states. Read in one
     * statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The programs' public ids, each once.
     */
    public function programsNamedOnAt(int $personKey, \DateTimeImmutable $at): array
    {
        $query = $this->namedOnClassesAt($at)->join('programs', 'programs.id', '=', 'sessions.program_id')
            ->where('session_instructors.person_id', $personKey);

        return array_values(array_map(strval(...), $query->distinct()->pluck('programs.public_id')->all()));
    }

    /**
     * The one rule of who is named to teach a session of a program at a moment: named on a class that is not
     * canceled by then, a draft as well as one published, as the registrations part reads its registrants,
     * whatever its times and its attendance. It is not the rule of who teaches now ({@see self::counted()}),
     * since what a session's instructors read with it does not end with the class.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function namedOnClassesAt(\DateTimeImmutable $at): QueryBuilder
    {
        $when = CarbonImmutable::instance($at)->utc()->format(self::MOMENT);

        return $this->connections->connection()->table('session_instructors')
            ->join('sessions', 'sessions.id', '=', 'session_instructors.session_id')
            ->whereIn('sessions.program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value))
            ->where(static function (QueryBuilder $query) use ($when): void {
                $query->whereNull('sessions.canceled_at')->orWhere('sessions.canceled_at', '>', $when);
            });
    }

    /**
     * The events whose list of instructors names a person, whatever each session's state, in one statement:
     * not the rule of who teaches now ({@see self::counted()}), so a class whose attendance is submitted is
     * among them, and its reader filters the rest.
     *
     * @param  Person  $person  The person.
     * @return list<int> The sessions' row keys, each once.
     */
    public function taughtSessionKeys(Person $person): array
    {
        return array_values(array_map(intval(...), SessionInstructor::query()->where('person_id', $person->id)->distinct()->pluck('session_id')->all()));
    }

    /**
     * Which of some sessions a person teaches now, as {@see self::listTaught()} answers it.
     *
     * @param  Person  $person  The person.
     * @param  list<Session>  $sessions  The sessions.
     * @return list<int> The row keys of those they teach.
     */
    public function taughtBy(Person $person, array $sessions): array
    {
        return $this->listTaught($person->id, array_map(static fn (Session $session): int => $session->id, $sessions));
    }

    /**
     * Which of some events a person teaches now, in one statement for all of them, by the one rule
     * {@see self::counted()} states: that of the relationship `instructor`, which {@see self::isSessionInstructor()}
     * asks of one event, so a person taken off a class, or a class done with, is reached no more at once.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return list<int> The row keys of those they teach.
     */
    #[\Override]
    public function listTaught(int $personKey, array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), $this->counted($personKey)->whereIn('sessions.id', $sessionKeys)->pluck('sessions.id')->all()));
    }

    /**
     * Which of some events each of some people teaches now, in one statement for them all, by the one rule
     * {@see self::counted()} states, as {@see self::listTaught()} answers for one.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<int>> By the person's row key, the row keys of the sessions they teach; one who teaches none is left out.
     */
    #[\Override]
    public function listTaughtByEach(array $personKeys, array $sessionKeys): array
    {
        if ($personKeys === [] || $sessionKeys === []) {
            return [];
        }
        $taught = [];
        foreach ($this->counted($personKeys)->whereIn('sessions.id', $sessionKeys)->get(['session_instructors.person_id', 'sessions.id']) as $row) {
            $taught[(int) $row->person_id][] = (int) $row->id;
        }

        return $taught;
    }

    /**
     * The classes a person teaches now, as {@see self::counted()} states them, of one program or of any.
     *
     * @param  int  $personKey  The person's row key.
     * @param  ?int  $programKey  Only the sessions of this program; null for the classes of any program.
     */
    #[\Override]
    public function queryClassesTaughtNow(int $personKey, ?int $programKey = null): QueryBuilder
    {
        $query = $this->counted($personKey)->select('sessions.id');

        return $programKey === null ? $query->whereIn('sessions.program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value)) : $query->where('sessions.program_id', $programKey);
    }

    /**
     * Whether a person teaches one session now, as {@see self::listTaught()} answers it.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    #[\Override]
    public function isSessionInstructor(int $personKey, int $sessionKey): bool
    {
        return $this->listTaught($personKey, [$sessionKey]) !== [];
    }

    /**
     * Whether a person is named an instructor of a class now, whatever became of it (PAY-74): an event that teaches
     * a program, canceled, done with or not; one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    #[\Override]
    public function isNamedInstructor(int $personKey, int $sessionKey): bool
    {
        return SessionInstructor::query()->where('person_id', $personKey)->where('session_id', $sessionKey)
            ->whereIn('session_id', Session::query()->whereKey($sessionKey)->whereIn('program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value))->select('id'))->exists();
    }

    /**
     * Whether a person may write and read the messages about the registrations of a class now (EVT-46): named
     * on it, as {@see namedOnClassesAt()} reads it now, and its time for messages not passed
     * ({@see messagesEndAt()}). One statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    #[\Override]
    public function canMessage(int $personKey, int $sessionKey): bool
    {
        $at = CarbonImmutable::instance($this->days->now());
        $endedAfter = CarbonImmutable::instance($this->days->movedByDays($at, -$this->messageDaysAfterEnd()))->utc()->format(self::MOMENT);

        return $this->namedOnClassesAt($at)
            ->where('session_instructors.person_id', $personKey)
            ->where('sessions.id', $sessionKey)
            ->where('sessions.ends_at', '>', $endedAfter)
            ->exists();
    }

    /**
     * The moment messages about a session's registrations end (EVT-46): the organization's number of days after
     * it ends, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $lastEnd  When it ends.
     */
    public function messagesEndAt(\DateTimeInterface $lastEnd): \DateTimeImmutable
    {
        return $this->days->movedByDays($lastEnd, $this->messageDaysAfterEnd());
    }

    /**
     * Whether the person teaches a session that counts now, by the one rule {@see self::counted()} states.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInstructor(Person $person): bool
    {
        return $this->counted($person->id)->exists();
    }

    /**
     * The moment the instructors' reach over a class whose attendance is not submitted ends (EVT-11): the
     * organization's number of days after it ends, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $lastEnd  When it ends.
     */
    public function getAuthorizationEndsAt(\DateTimeInterface $lastEnd): \DateTimeImmutable
    {
        return $this->days->movedByDays($lastEnd, $this->getDaysAfterEnd());
    }

    /**
     * The sessions a person teaches that count now, as one rule for the menu's Teaching and the relationship
     * `instructor` alike: they are an instructor of it, it is published, or private, which is never
     * published and counts as any other session does, it is not canceled, it takes registrations here, and it
     * has not ended, or its attendance is not submitted and the organization's number of days
     * have not passed since it ended ({@see self::getAuthorizationEndsAt()}). From then on its
     * instructors reach it no more, as once its attendance is submitted, and an admin who manages sessions
     * takes and submits it.
     *
     * @param  int|list<int>  $personKey  The person's row key, or the row keys of some people.
     */
    private function counted(int|array $personKey): QueryBuilder
    {
        $at = CarbonImmutable::instance($this->days->now());
        $now = $at->format(self::MOMENT);
        $endedAfter = CarbonImmutable::instance($this->days->movedByDays($at, -$this->getDaysAfterEnd()))->utc()->format(self::MOMENT);

        return $this->connections->connection()->table('session_instructors')
            ->join('sessions', 'sessions.id', '=', 'session_instructors.session_id')
            ->whereIn('session_instructors.person_id', is_int($personKey) ? [$personKey] : $personKey)
            // A private session is never published, and counts as any other does; a draft counts for nothing.
            ->where(static function (QueryBuilder $shown): void {
                $shown->whereNotNull('sessions.published_at')->orWhere('sessions.private', true);
            })
            ->whereNull('sessions.canceled_at')
            // A session nobody registers for here has no roster to take, so it counts for nothing.
            ->whereIn('sessions.program_id', static fn (QueryBuilder $programs): QueryBuilder => $programs->select('id')->from('programs')->where('registration', SessionRegistration::Here->value))
            ->where(static function (QueryBuilder $counts) use ($now, $endedAfter): void {
                $counts->where('sessions.ends_at', '>', $now)->orWhere(static function (QueryBuilder $open) use ($endedAfter): void {
                    // It ended fewer than the organization's days ago.
                    $open->whereNull('sessions.attendance_submitted_at')->where('sessions.ends_at', '>', $endedAfter);
                });
            });
    }

    /**
     * How many days after a session ends messages about its registrations may be written, 1 at least.
     */
    private function messageDaysAfterEnd(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::MESSAGE_DAYS_AFTER_END));
    }

    /**
     * How many days after a session ends its instructors' reach ends, 1 at least.
     */
    public function getDaysAfterEnd(): int
    {
        return max(1, $this->settings->integer(SessionSettings::INSTRUCTOR_DAYS_AFTER_END));
    }

    /**
     * Whether a person is named to teach a session, whatever it is and whatever became of it: a draft and a
     * private one included, which its named instructors read (EVT-11); one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    public function isNamedOn(int $personKey, int $sessionKey): bool
    {
        return SessionInstructor::query()->where('person_id', $personKey)->where('session_id', $sessionKey)->exists();
    }
}
