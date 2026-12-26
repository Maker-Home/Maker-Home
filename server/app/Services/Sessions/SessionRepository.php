<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Access\UnlockChanges;
use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\Sessions\RecordedTimesRemoval;
use App\Contracts\Sessions\SessionAttendance;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Sessions\SessionAccessTool;
use App\Models\Sessions\SessionArea;
use App\Services\Programs\ProgramCertifications;
use App\Services\SessionChangeRequests\PendingChangeRequests;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\GuestRule;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlace;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionRuleSet;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimes;
use App\Support\Sessions\SessionTimesInput;
use App\Support\Sessions\Spans;
use App\Support\Sessions\TimeSpan;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The sessions (EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-25, EVT-26, EVT-28, EVT-29, AGE-4, AGR-4): the one
 * place a session is made, changed, given its times and place, published and canceled, and found. Who may do
 * so is the permission function's; each change is audited.
 *
 * A session is made a draft, or a private session, under its program, which it always names, and what the
 * call leaves out is filled from a previous session where one is named. Its title, text, categories, who can
 * come, whether agreements are asked, its prices, its materials fee, its seats and its picture are its
 * program's and are never written on it: they are read from the program at each moment
 * ({@see SessionRules}), so a change on the program holds for every session of it at once, until the session
 * is over or canceled and keeps what it ran at ({@see SessionRecords}), which nothing here changes. A session
 * has one start and one end; a new session sent with no end ends a length after its start, its program's as
 * it is at that moment, else the previous session's. Its program changes only while it is not published. A
 * new session names no retired area or program, and a change keeps one the session names already. A session
 * of a class given another program while anyone named on it is not on that program's list of instructors is
 * refused, so a session's instructors are always from its program's list (CERT-11). What its registrations
 * open (EVT-34) is taken when it is made, a previous session's where one is named, else a class's program's
 * usual arrangement, else what a new arrangement starts with, and a repeat takes its event's (EVT-1, EVT-15);
 * it is then the session's own, changed only by setting it whole, and a later change on the program changes
 * no session. Its places come here found and reached by the caller; nothing here decides who may enter. A
 * session in areas books its areas, one or more, in order, each held for the whole session or for a part of
 * it ({@see SessionArea}), and its calendar place is the first area it books, worked out at each read; every
 * session that is not canceled holds its areas, a draft's and a private session's too (EVT-25). Two sessions
 * in one area at the same time are a double booking, warned of and never refused: a save that would overlap
 * another session's span in an area it names is answered `areaClash`, naming the other session and its time,
 * and saves nothing, unless the caller says to save it anyway. The check is {@see Spans}, made under a lock
 * on each area's row taken in row-key order, so of two saves at once one waits for the other and then sees
 * it; two sessions clash only where they name the same area, so one in a shop does not hold the building it
 * is in, nor one in the building a shop inside it; two spans that only touch do not clash, and the spans of
 * one save never clash with each other, so an area named twice on a session, or two overlapping parts, are
 * saved as named. A session online or elsewhere holds no area. Its state is worked out from its moments
 * ({@see Session::state()}); a published session is never taken back or made private but canceled, with a
 * reason, and a move after publishing keeps its moment and its reason. The hooks `session.published`,
 * `session.changed`, with the fields that changed, and `session.canceled` are announced for a published
 * session alone, in the transaction that made the change. An import run alone brings a session (MIG-6),
 * with its instructors and the import's own published state whether it is over or not, and publishes a draft
 * it brought that the source holds registrations for; its work is the import's, so nothing is announced for
 * it (MIG-22).
 */
final readonly class SessionRepository
{
    /** The fewest and most categories a session names. */
    public const int MOST_CATEGORIES = 8;

    /** The key of what publishing a class with nobody teaching it lacks, as the session's instructors are named (EVT-18). */
    public const string INSTRUCTORS = 'instructors';

    /** What publishing a class with nobody teaching it lacks, in the words a person reads (EVT-18). */
    public const string NEEDS_INSTRUCTOR = 'It needs an instructor.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  AreaRepository  $areas  The areas sessions are held in, and the lock on one.
     * @param  ProgramRepository  $programs  The programs.
     * @param  HookAnnouncer  $hooks  Announces a published session's changes.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  SessionDays  $days  The time now, and a moment's day and time where the organization is.
     * @param  SessionRules  $rules  What an event is and who can come, a class's from its program.
     * @param  SessionRecords  $records  Records what a class ran at when it is canceled.
     * @param  ProgramCertifications  $certifications  Whether a class's program requires a certification, which takes away its guests.
     * @param  SessionInstructors  $instructors  Who is named on a session given another program, and names who teaches a session brought.
     * @param  ProgramInstructorList  $programInstructors  Who is on that program's list of instructors.
     * @param  SessionAttendance  $attendance  Whether a session holds attendance, so its times are not moved.
     * @param  PendingChangeRequests  $changeRequests  Withdraws an instructor's request waiting on a session moved or canceled.
     * @param  RecordedTimesRemoval  $removal  Removes what is recorded of a class before it is given another start.
     * @param  ActorContext  $actors  Who acts, since only an import run brings a session.
     * @param  RequestMemo  $memo  Keeps each session's areas for a request that only reads, so the answer and the checks of registering read them once.
     * @param  UnlockChanges  $unlockChanges  Tells the access part of the places a session's change unlocks or locks.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AreaRepository $areas,
        private ProgramRepository $programs,
        private HookAnnouncer $hooks,
        private SettingsReader $settings,
        private SessionDays $days,
        private SessionRules $rules,
        private SessionRecords $records,
        private ProgramCertifications $certifications,
        private SessionInstructors $instructors,
        private ProgramInstructorList $programInstructors,
        private SessionAttendance $attendance,
        private PendingChangeRequests $changeRequests,
        private RecordedTimesRemoval $removal,
        private ActorContext $actors,
        private RequestMemo $memo,
        private UnlockChanges $unlockChanges,
    ) {}

    /**
     * Make a session of a program: a draft, or a private session.
     *
     * @param  ProgramDetails  $program  The program it is a session of, not retired.
     * @param  SessionInput  $input  Its own facts as sent.
     * @param  ?Session  $from  A previous session it starts from, as the step that resolves input ids found it; null for none.
     * @param  ?SessionPlaceInput  $place  Where it is; null to take the previous session's, or none.
     * @param  SessionTimesInput  $times  Its start, its end and the areas it books.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it books is held.
     * @param  ?\Closure(): bool  $readsEverySession  For a double booking, whether the person who saves may read every session, asked only where the other session is one they may not otherwise read; null to name every session, for an admin's own operations.
     * @param  ?SessionAccess  $access  What its registrations open, its places found and reached; null for the previous session's, else its program's.
     * @return Session|Refusal A refusal: `unknownReference` naming the field for a previous session or an
     *                         area that is not on record or is retired; `invalidArgument` naming the field for
     *                         an end left out with nothing to take it from, a session in areas that names none,
     *                         or of another place that names one, or a part of an area outside the session;
     *                         `guestsNotAllowed` for guests where what it would be takes none; `areaClash` for
     *                         a time an area it books is held, unless a double booking is allowed.
     */
    public function create(ProgramDetails $program, SessionInput $input, ?Session $from, ?SessionPlaceInput $place, SessionTimesInput $times, bool $allowDoubleBooking = false, ?\Closure $readsEverySession = null, ?SessionAccess $access = null): Session|Refusal
    {
        // A session started from another keeps the terms it copies (EVT-15); a new one starts from its program's.
        $base = self::fromProgram($from !== null ? $this->startedFrom($from) : $this->blank($program->key), $program, $from === null);
        $access ??= $from !== null ? $this->accessOf([$from])[$from->id] : $program->access;
        $facts = $this->applied($base, $input, null);
        if ($facts instanceof Refusal) {
            return $facts;
        }
        $this->holdNamedAreas($times->areas);
        $resolvedPlace = $place !== null ? self::placeOf($place) : ($from !== null ? self::storedPlace($from) : null);
        // An end left out is its program's length after its start, else the previous session's length.
        $span = $this->spanOf($times, $program->lengthSeconds ?? ($from === null ? null : self::lengthOf($from)));
        if ($span instanceof Refusal) {
            return $span;
        }
        // A session started from a previous one in areas, sent no place and no areas, books the previous one's
        // areas for the whole of it.
        $planned = $times->areas === [] && $place === null && $from !== null && $resolvedPlace?->type === SessionPlaceType::Area
            ? $this->areasCopied($span, $from)
            : $this->plannedOf($span, $times->areas, $resolvedPlace?->type, []);
        if ($planned instanceof Refusal) {
            return $planned;
        }

        return $this->connections->connection()->transaction(function () use ($facts, $resolvedPlace, $planned, $access, $allowDoubleBooking, $readsEverySession): Session|Refusal {
            $clash = $this->areaClashes(SessionTimes::wantedByArea([$planned]), [], 'areas', $readsEverySession);
            if ($clash !== null && ! $allowDoubleBooking) {
                return $clash;
            }

            return $this->make($facts, $resolvedPlace, $planned, null, false, $access);
        });
    }

    /**
     * Bring a session from an import source (MIG-6): made as {@see create()} makes one with no previous
     * session, through {@see make()}, with the people who teach it named by the instructors part's own
     * writer ({@see SessionInstructors::set()}), which sends nothing, in the same transaction, and published
     * at once where it is brought published, of a class or an event, whether it is over or not, since
     * a session of the past is the history its registrations are brought to. One brought published is held
     * to what publishing asks of it ({@see lacksToPublish()}), a session's instructor among it, so a class is
     * published only with someone named to teach it (EVT-18), unless the source holds registrations for it: the
     * source published it, people registered, and it is published as the source shows it. A refusal of any
     * step writes nothing. A class
     * takes its program's access, but one brought published keeps no door unlocked (EVT-39). Only an import
     * run brings one.
     *
     * @param  SessionInput  $input  Its facts as the import gives them.
     * @param  SessionPlaceInput  $place  Where it is.
     * @param  SessionTimesInput  $times  Its start, its end and the areas it books.
     * @param  bool  $published  Whether it is brought published; a draft otherwise.
     * @param  list<Person>  $instructors  Who teaches it, each once, eight at most; for a class, people on its program's list of instructors; none for nobody.
     * @param  bool  $registered  Whether the source holds registrations for it, so a class is published with nobody named to teach it.
     * @return Session|Refusal A refusal as {@see create()} gives one for its facts, place and times,
     *                         `sessionIncomplete`, as {@see publish()} gives it, for one brought published
     *                         that lacks what publishing it needs, or one {@see SessionInstructors::set()}
     *                         gives for its instructors.
     *
     * @throws \LogicException When anyone but an import run acts.
     */
    public function bring(SessionInput $input, SessionPlaceInput $place, SessionTimesInput $times, bool $published, array $instructors = [], bool $registered = false): Session|Refusal
    {
        if ($this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run brings an event.');
        }
        $program = $input->programId === null ? null : $this->programs->find($input->programId);
        if ($program === null || $program->retired) {
            return self::unknown('programId', 'No program in use has that id.');
        }
        $base = self::fromProgram($this->blank($program->key), $program);
        // A session brought published takes no door kept unlocked, so an import never unlocks one (EVT-39).
        $access = $published ? $program->access->withoutUnlocks() : $program->access;
        $facts = $this->applied($base, $input, null);
        if ($facts instanceof Refusal) {
            return $facts;
        }
        $resolvedPlace = self::placeOf($place);
        $span = $this->spanOf($times, $program->lengthSeconds);
        if ($span instanceof Refusal) {
            return $span;
        }
        $planned = $this->plannedOf($span, $times->areas, $resolvedPlace->type, []);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        if ($published) {
            $missing = self::lacksToPublish(
                true,
                ! $program->isClass() || $instructors !== [] || $registered,
                $program->registration,
                $program->whoCanCome->audience,
                array_values(array_filter($program->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired)),
            );
            if ($missing !== []) {
                return self::incomplete($missing);
            }
        }

        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            $made = $this->make($facts, $resolvedPlace, $planned, null, $published, $access);
            $named = $instructors === [] ? true : $this->instructors->set($made, $instructors);
            if ($named instanceof Refusal) {
                $connection->rollBack();

                return $named;
            }
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }

        return $made;
    }

    /**
     * Change a session's details: everything but its times and its place. A change that changes nothing writes
     * nothing.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @param  SessionInput  $input  What changes.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person, for the words of a
     *                                            refusal that names who is not on a program's list; null to
     *                                            name nobody.
     * @return Session|Refusal A refusal: `sessionCanceled` for a canceled session; `privateNotPublished` for a
     *                         published event made private; `programFixed` for a published session, or a class
     *                         that keeps what it ran at, given another program; `notProgramInstructor` naming
     *                         `programId` for an event given a program while a person named on it is not on that
     *                         program's list of instructors; and those of {@see create()} for its facts.
     */
    public function change(Session $session, SessionInput $input, ?\Closure $reaches = null): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $input, $reaches): Session|Refusal {
            $locked = self::lock($session);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            if ($input->private === true && $locked->published_at !== null) {
                return self::privateNotPublished('A published event is never made private: cancel it instead.', 'private');
            }
            $before = $this->getDetails($locked);
            $after = $this->applied($before, $input, $before, $locked);
            if ($after instanceof Refusal) {
                return $after;
            }
            $notListed = $after->programKey !== $before->programKey ? $this->notOnProgramList($locked, $after->programKey, $reaches) : null;
            if ($notListed !== null) {
                return $notListed;
            }
            $changed = self::changedFields($before, $after);
            if ($changed !== []) {
                $this->writeDetails($locked, $after);
                $locked->save();
                if ($locked->state() === SessionState::Published) {
                    $this->hooks->announce(HookName::SessionChanged, ['sessionId' => $locked->public_id], $changed);
                }
            }
            $session->setRawAttributes($locked->getAttributes(), true);

            return $session;
        });
    }

    /**
     * The refusal of a session given a program while someone named on it is not on that program's list of
     * instructors (CERT-11, EVT-11); null where everyone named is on it. The words name each such person
     * only where the caller reaches every one of them, and otherwise say only that one is not.
     *
     * @param  Session  $session  The session, locked, so nobody is named on it meanwhile.
     * @param  int  $programKey  The row key of the program it is given.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person; null for nobody.
     */
    private function notOnProgramList(Session $session, int $programKey, ?\Closure $reaches): ?Refusal
    {
        $named = $this->instructors->of([$session])[$session->id] ?? [];
        $program = $this->programs->getByKeys([$programKey])[$programKey] ?? throw new \LogicException('A program given to a session is on record.');
        // A session's hosts are anyone on the roll (EVT-11).
        if ($named === [] || ! $program->isClass()) {
            return null;
        }
        $on = $this->programInstructors->listInstructors($programKey, array_map(static fn (Person $person): int => $person->id, $named));
        $off = array_values(array_filter($named, static fn (Person $person): bool => ! in_array($person->id, $on, true)));
        if ($off === []) {
            return null;
        }
        $reachesAll = $reaches !== null && array_filter($off, static fn (Person $person): bool => ! $reaches($person)) === [];
        $names = array_map(static fn (Person $person): string => $person->display_name, $off);
        $last = array_pop($names);
        $message = match (true) {
            ! $reachesAll => "An instructor of this event is not an instructor of {$program->name}.",
            $names === [] => "{$last} is not an instructor of {$program->name}.",
            default => implode(', ', $names)." and {$last} are not instructors of {$program->name}.",
        };

        return new Refusal(RefusalCode::NotProgramInstructor, $message, 'A person named on the event is not on the list of instructors of the program it is given.', ['programId' => "Every instructor of the event must be an instructor of {$program->name}."]);
    }

    /**
     * Give a session its times and its place: the one writer of either. What is not sent stays as it is: an
     * end left out keeps the session's length after a start sent, and the areas left out stay, each part
     * moved with the start. A session that holds attendance, a check-in or a no-show mark, keeps its start
     * and its end. A published session moved keeps the moment and the reason.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @param  SessionSchedule  $schedule  Its times, place and reason, each as sent.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it books is held.
     * @param  ?\Closure(): bool  $readsEverySession  For a double booking, whether the person who moves it may read every session, asked only where the other session is one they may not otherwise read; null to name every session, for an admin's own operations.
     * @return Session|Refusal A refusal: `sessionCanceled`; `sessionEnded` for a session that is over;
     *                         `invalidArgument` naming each field sent for a published session given its times
     *                         or its place by a change, naming `reason` for a published session moved with none,
     *                         or the times or an area at fault; `unknownReference` naming an area not on record,
     *                         or retired and not booked by the session already; `attendanceTaken` naming
     *                         `startsAt` for a session that holds attendance given another start or end;
     *                         `areaClash`, unless a double booking is allowed.
     */
    public function schedule(Session $session, SessionSchedule $schedule, bool $allowDoubleBooking = false, ?\Closure $readsEverySession = null): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $schedule, $allowDoubleBooking, $readsEverySession): Session|Refusal {
            $locked = self::lock($session);
            $this->holdNamedAreas($schedule->areas ?? []);
            $checked = $this->checkedSchedule($locked, $schedule);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            [$place, $planned, $published] = $checked;
            $clash = $this->areaClashes(SessionTimes::wantedByArea([$planned]), [$locked->id], 'areas', $readsEverySession);
            if ($clash !== null && ! $allowDoubleBooking) {
                return $clash;
            }
            $changed = $this->changedTimes($locked, $place, $planned);
            if (in_array('startsAt', $changed, true)) {
                // A start pressed for the old time is no start of the new one (INS-2).
                $this->removal->deleteForSession($locked->id);
            }
            $locked->starts_at = CarbonImmutable::instance($planned->span->start);
            $locked->ends_at = CarbonImmutable::instance($planned->span->end);
            if (in_array('areas', $changed, true)) {
                self::writeAreas($locked, $planned->areas);
            }
            if (in_array('place', $changed, true)) {
                self::writePlace($locked, $place);
            }
            if ($changed !== [] && $published) {
                $locked->moved_at = CarbonImmutable::instance($this->days->now());
                $locked->move_reason = $schedule->reason;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            if ($changed !== []) {
                // A request of its instructor's waiting on it is moot once it is moved (EVT-11).
                $this->changeRequests->withdrawOf($locked);
            }
            if ($changed !== [] && $published) {
                $this->hooks->announce(HookName::SessionChanged, ['sessionId' => $locked->public_id], $changed);
            }
            if (array_intersect(['startsAt', 'endsAt'], $changed) !== []) {
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $session->setRawAttributes($locked->getAttributes(), true);

            return $session;
        });
    }

    /**
     * Whether an event could be given some times and a place, and whether that would change anything, as
     * {@see schedule()} judges it, with nothing written and nothing locked: for a request to move a class,
     * which is asked of an admin to make (EVT-11). A double booking is not asked, since it is the admin's
     * to see when the move is made.
     *
     * @param  Session  $session  The session.
     * @param  SessionSchedule  $schedule  Its times, place and reason as they would stand.
     * @return array{0: bool, 1: SessionTimes}|Refusal Whether it would change its times, its areas or its place, and
     *                                                 its times as they would stand, an end left out worked out as
     *                                                 {@see schedule()} works it out; a refusal as {@see schedule()}
     *                                                 gives one, but `areaClash`.
     */
    public function wouldSchedule(Session $session, SessionSchedule $schedule): array|Refusal
    {
        $stored = Session::query()->whereKey($session->id)->firstOrFail();
        $checked = $this->checkedSchedule($stored, $schedule);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        [$place, $planned] = $checked;

        return [$this->changedTimes($stored, $place, $planned) !== [], $planned];
    }

    /**
     * The checks of giving a session its times and its place that come before its areas are asked: one
     * canceled or over, a published one given its times by a change or moved with no reason, times at fault, an area at fault or not on
     * record, and a session that holds attendance given another start or end. Giving the session its times,
     * asking for a move and approving one all ask these, so each refuses alike.
     *
     * @param  Session  $session  The session as it is stored.
     * @param  SessionSchedule  $schedule  Its times, place and reason, each as sent.
     * @return array{0: ?SessionPlace, 1: SessionTimes, 2: bool}|Refusal The place, the times with the areas as they would stand, and whether it is published; or a refusal as schedule() gives one.
     */
    private function checkedSchedule(Session $session, SessionSchedule $schedule): array|Refusal
    {
        if ($session->canceled_at !== null) {
            return self::canceled();
        }
        if ($this->isOver($session)) {
            return self::ended();
        }
        $published = $session->state() === SessionState::Published;
        if ($published && ! $schedule->byMove) {
            return StandardRefusals::invalidArgument(array_fill_keys($schedule->sent(), 'A published event is moved, with its reason.'));
        }
        if ($published && $schedule->reason === null) {
            return StandardRefusals::invalidArgument(['reason' => 'A published event says why it moves.']);
        }
        $place = $schedule->place === null ? self::storedPlace($session) : self::placeOf($schedule->place);
        $stored = $this->timesOf($session);
        $start = $schedule->startsAt ?? $stored->span->start;
        $end = $schedule->endsAt ?? ($schedule->startsAt === null ? $stored->span->end : $start->add($stored->span->start->diff($stored->span->end)));
        if ($end <= $start) {
            return StandardRefusals::invalidArgument([$schedule->endsAt === null ? 'startsAt' : 'endsAt' => 'An event ends after it starts.']);
        }
        $span = new TimeSpan($start, $end, $session->id);
        if ($schedule->areas !== null) {
            $planned = $this->plannedOf($span, $schedule->areas, $place?->type, array_map(static fn (BookedArea $area): int => $area->areaKey, $stored->areas));
            if ($planned instanceof Refusal) {
                return $planned;
            }
        } else {
            $planned = $this->keptAreas($span, $stored, $place?->type);
            if ($planned instanceof Refusal) {
                return $planned;
            }
        }
        $moved = $start != $stored->span->start || $end != $stored->span->end;
        if ($moved && $this->attendance->listWithAttendance([$session->id]) !== []) {
            return new Refusal(
                RefusalCode::AttendanceTaken,
                'People are checked in or marked no-shows at this event, so its time is not changed.',
                'The event holds attendance and is sent with another start or end.',
                ['startsAt' => 'It holds attendance and keeps its time.'],
            );
        }

        return [$place, $planned, $published];
    }

    /**
     * The areas a session keeps where none are sent: those it books, each part moved as far as its start
     * moves, for a session in areas; none for another place.
     *
     * @param  TimeSpan  $span  Its times as they would stand.
     * @param  SessionTimes  $stored  Its times and areas as they stand.
     * @param  ?SessionPlaceType  $type  The type of its place as it would stand; null for none.
     * @return SessionTimes|Refusal A refusal with code `invalidArgument` naming `areas` for a session in areas
     *                              that books none, or a part that would lie outside the session.
     */
    private function keptAreas(TimeSpan $span, SessionTimes $stored, ?SessionPlaceType $type): SessionTimes|Refusal
    {
        if ($type !== SessionPlaceType::Area) {
            return new SessionTimes($span);
        }
        if ($stored->areas === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        $distance = $stored->span->start->diff($span->start);
        $areas = [];
        foreach ($stored->areas as $area) {
            $moved = $area->moved(static fn (\DateTimeImmutable $moment): \DateTimeImmutable => $moment->add($distance));
            if ($moved->startsAt !== null && $moved->endsAt !== null && ($moved->startsAt < $span->start || $moved->endsAt > $span->end)) {
                return StandardRefusals::invalidArgument(['areas' => 'A part of an area would lie outside the event: send its areas.']);
            }
            $areas[] = $moved;
        }

        return new SessionTimes($span, $areas);
    }

    /**
     * The API's names of what giving a session some times and a place changes: `startsAt`, `endsAt`, `areas`
     * and `place`, each where it differs.
     *
     * @param  Session  $session  The session as it is stored.
     * @param  ?SessionPlace  $place  Its place as it would stand.
     * @param  SessionTimes  $planned  Its times and areas as they would stand.
     * @return list<string>
     */
    private function changedTimes(Session $session, ?SessionPlace $place, SessionTimes $planned): array
    {
        $stored = $this->timesOf($session);
        $samePlace = $place === null ? $session->place_type === null : $place->sameAs(self::storedPlace($session));
        $sameAreas = count($stored->areas) === count($planned->areas) && array_filter(array_keys($stored->areas), static fn (int $index): bool => ! $stored->areas[$index]->sameAs($planned->areas[$index])) === [];

        return array_keys(array_filter([
            'startsAt' => $stored->span->start != $planned->span->start,
            'endsAt' => $stored->span->end != $planned->span->end,
            'areas' => ! $sameAreas,
            'place' => ! $samePlace,
        ]));
    }

    /**
     * Set what a session's registrations open, whole: its areas, its tools with whether each waits for an
     * instructor, the window around the session and whether an outside door waits. A setting that changes
     * nothing writes nothing.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @param  SessionAccess  $access  What they open from now, its places found and reached.
     * @param  ?\Closure(SessionAccess, SessionAccess): (SessionAccess|Refusal)  $keep  What the session is given, from its
     *                                                                                  own arrangement read under its lock
     *                                                                                  and `$access` (the places its caller
     *                                                                                  may not see kept as they stand), or
     *                                                                                  its refusal; null to give it `$access`.
     * @return Session|Refusal A refusal with code `sessionCanceled` for a canceled session, or the one `$keep` gives.
     */
    public function setAccess(Session $session, SessionAccess $access, ?\Closure $keep = null): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $access, $keep): Session|Refusal {
            $locked = self::lock($session);
            if ($locked->canceled_at !== null) {
                return self::canceled();
            }
            $own = $this->accessOf([$locked])[$locked->id];
            $access = $keep === null ? $access : $keep($own, $access);
            if ($access instanceof Refusal) {
                return $access;
            }
            if (! $access->sameAs($own)) {
                self::writeAccess($locked, $access);
                if ($locked->isDirty()) {
                    $locked->save();
                }
                $this->writeAccessPlaces($locked, $access);
                $this->unlocksChanged($own, $access);
            }
            $session->setRawAttributes($locked->getAttributes(), true);

            return $session;
        });
    }

    /**
     * What some sessions' registrations open: their places read in two statements for all of them.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionAccess> By the sessions' row keys.
     */
    public function accessOf(array $sessions): array
    {
        $areas = [];
        $tools = [];
        foreach ($sessions as $session) {
            $areas[$session->id] = [];
            $tools[$session->id] = [];
        }
        if ($areas === []) {
            return [];
        }
        $unlocks = [];
        foreach (SessionAccessArea::query()->whereIn('session_id', array_keys($areas))->orderBy('id')->get()->all() as $row) {
            $areas[$row->session_id][] = $row->area_id;
            if ($row->unlock_seconds !== null) {
                $unlocks[$row->session_id][$row->area_id] = $row->unlock_seconds;
            }
        }
        $toolUnlocks = [];
        foreach (SessionAccessTool::query()->whereIn('session_id', array_keys($tools))->orderBy('id')->get()->all() as $row) {
            $tools[$row->session_id][$row->tool_id] = $row->instructor_first;
            if ($row->unlock_seconds !== null) {
                $toolUnlocks[$row->session_id][$row->tool_id] = $row->unlock_seconds;
            }
        }
        $access = [];
        foreach ($sessions as $session) {
            $access[$session->id] = new SessionAccess($areas[$session->id], $tools[$session->id], $session->access_starts_before_seconds, $session->access_ends_after_seconds, $session->instructor_first_at_outside_doors, $unlocks[$session->id] ?? [], $toolUnlocks[$session->id] ?? []);
        }

        return $access;
    }

    /**
     * Publish a session. One published already is answered as it stands, and nothing is announced again.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @return Session|Refusal A refusal: `sessionCanceled`; `privateNotPublished` for a private event;
     *                         `sessionEnded` for an event that has ended; `sessionIncomplete` naming each thing
     *                         missing: a place, for a class an instructor (EVT-18), and where a person
     *                         registers here, a member's price and, unless it is for members, a nonmember's,
     *                         read as {@see SessionRules} reads them, a class's from its program.
     */
    public function publish(Session $session): Session|Refusal
    {
        return $this->published($session, false);
    }

    /**
     * Publish a draft an import brought that the source holds registrations for (MIG-6), as {@see bring()}
     * publishes one brought published: whether it is over or not, and a class whether or not anyone is named
     * to teach it, since the source published it and people registered. Its work is the import's, so nothing
     * is announced for it (MIG-22). One published already is answered as it stands. Only an import run, or a
     * script acting as the import, publishes one so.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @return Session|Refusal A refusal as {@see publish()} gives one, but never `sessionEnded` and never for
     *                         want of an instructor.
     *
     * @throws \LogicException When anyone but the import acts.
     */
    public function publishBrought(Session $session): Session|Refusal
    {
        if ($this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run publishes a session as it brings one.');
        }

        return $this->published($session, true);
    }

    /**
     * Publish a session, by {@see publish()} or {@see publishBrought()}.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @param  bool  $brought  Whether it is published as an import brings one: over or not, taught or not.
     */
    private function published(Session $session, bool $brought): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $brought): Session|Refusal {
            $locked = self::lock($session);
            $state = $locked->state();
            if ($state === SessionState::Canceled) {
                return self::canceled();
            }
            if ($state === SessionState::Private) {
                return self::privateNotPublished('A private event is never published.', 'private');
            }
            if ($state === SessionState::Draft) {
                if (! $brought && $this->isOver($locked)) {
                    return self::ended();
                }
                $rules = $this->rules->one($locked);
                $taught = $brought || ! $rules->program->isClass() || ($this->instructors->of([$locked])[$locked->id] ?? []) !== [];
                $missing = self::lacksToPublish($locked->place_type !== null, $taught, $rules->program->registration, $rules->whoCanCome->audience, $rules->offered());
                if ($missing !== []) {
                    return self::incomplete($missing);
                }
                $locked->published_at = CarbonImmutable::instance($this->days->now());
                $locked->save();
                $this->hooks->announce(HookName::SessionPublished, ['sessionId' => $locked->public_id]);
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $session->setRawAttributes($locked->getAttributes(), true);

            return $session;
        });
    }

    /**
     * What an event lacks that publishing it needs, by the field each is about, in the words a person
     * reads: a place, for a class an instructor (EVT-18), and where a person registers here, for each
     * pricing level offered a member's price and, unless it is for members, a nonmember's. A session as it
     * would stand is asked too, as an import asks it before it changes a published session still to come.
     *
     * @param  bool  $hasPlace  Whether it has a place.
     * @param  bool  $taught  Whether someone teaches it, as a class needs; true for an event.
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  ProgramAudience  $audience  Who it is for: its program's.
     * @param  list<PricingLevelDetails|PricingLevelInput>  $levels  The pricing levels offered, in order: its program's.
     * @return array<string, string>
     */
    public static function lacksToPublish(bool $hasPlace, bool $taught, SessionRegistration $registration, ProgramAudience $audience, array $levels): array
    {
        $missing = [];
        if (! $hasPlace) {
            $missing['place'] = 'It needs a place.';
        }
        if (! $taught) {
            $missing[self::INSTRUCTORS] = self::NEEDS_INSTRUCTOR;
        }
        $onTheProgram = ' Set it on the program.';
        foreach ($registration === SessionRegistration::Here ? $levels : [] as $place => $level) {
            $field = PricingLevels::FIELD.'.'.$place;
            if ($level->memberPrice === null) {
                $missing[$field.'.memberPrice'] = 'People register here, so it needs a member\'s price, zero where it is free.'.$onTheProgram;
            }
            if ($audience === ProgramAudience::Everyone && $level->nonmemberPrice === null) {
                $missing[$field.'.nonmemberPrice'] = 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.'.$onTheProgram;
            }
        }

        return $missing;
    }

    /**
     * The refusal of publishing a session that lacks what publishing it needs.
     *
     * @param  array<string, string>  $missing  What it lacks, by field, in the words a person reads.
     */
    public static function incomplete(array $missing): Refusal
    {
        return new Refusal(RefusalCode::SessionIncomplete, 'This event lacks what publishing it needs.', 'The event lacks '.implode(', ', array_keys($missing)).'.', $missing);
    }

    /**
     * Cancel a session, with a reason: it frees its areas, and a published one stays on the calendar,
     * marked, until it is over. A class records what it ran at, in the same transaction
     * ({@see SessionRecords}). One canceled already is answered as it stands.
     *
     * @param  Session  $session  The session; it is given the stored values after the change.
     * @param  string  $reason  Why, as people will read it.
     * @return Session|Refusal A refusal with code `sessionEnded` for a session that is over.
     */
    public function cancel(Session $session, string $reason): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $reason): Session|Refusal {
            $locked = self::lock($session);
            if ($locked->canceled_at === null) {
                if ($this->isOver($locked)) {
                    return self::ended();
                }
                $published = $locked->state() === SessionState::Published;
                $locked->canceled_at = CarbonImmutable::instance($this->days->now());
                $locked->cancel_reason = $reason;
                $this->records->record($locked, $this->programs->getByKeys([$locked->program_id])[$locked->program_id] ?? throw new \LogicException('A session names a program that is not on record.'));
                // A request of its instructor's waiting on it is moot once it is canceled (EVT-11).
                $this->changeRequests->withdrawOf($locked);
                if ($published) {
                    $this->hooks->announce(HookName::SessionCanceled, ['sessionId' => $locked->public_id]);
                }
                $this->unlocksChanged($this->accessOf([$locked])[$locked->id]);
            }
            $session->setRawAttributes($locked->getAttributes(), true);

            return $session;
        });
    }

    /**
     * Write a session whose facts, place and times were checked, in the open transaction: for a repeat and
     * for a new session. A published one is announced.
     *
     * @param  SessionDetails  $facts  Its facts, settled.
     * @param  ?SessionPlace  $place  Its place; null for none.
     * @param  SessionTimes  $times  Its start and end, and the areas it books.
     * @param  ?int  $firstOfRun  The row key of the first session of its run, for a repeat.
     * @param  bool  $published  Whether it is published as it is made.
     * @param  SessionAccess  $access  What its registrations open, its places found.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function make(SessionDetails $facts, ?SessionPlace $place, SessionTimes $times, ?int $firstOfRun, bool $published, SessionAccess $access): Session
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('An event is made inside a transaction.');
        }
        $session = new Session([
            'first_of_run_session_id' => $firstOfRun,
            'published_at' => $published ? CarbonImmutable::instance($this->days->now()) : null,
            'starts_at' => CarbonImmutable::instance($times->span->start),
            'ends_at' => CarbonImmutable::instance($times->span->end),
        ]);
        $this->writeDetails($session, $facts);
        self::writePlace($session, $place);
        self::writeAccess($session, $access);
        $session->save();
        $this->writeAccessPlaces($session, $access);
        self::writeAreas($session, $times->areas);
        if ($published) {
            $this->hooks->announce(HookName::SessionPublished, ['sessionId' => $session->public_id]);
            $this->unlocksChanged($access);
        }

        return $session;
    }

    /**
     * Whether some spans would clash in the areas they are wanted in with what the sessions held there hold,
     * checked under a lock on each area's row, taken in row-key order and held to the end of the
     * transaction, so the save that follows is seen by the next check. In each area a span held is a row of
     * a session naming that same area, for its part, else for the session: an area above or inside it is
     * another. The refusal names the other session to a person who may read it, and gives only its times and
     * the area to one who may not, as for a draft or a private use of the area (EVT-25): a published session
     * that is not private is read by anyone, and any other by a person who may read every session.
     *
     * @param  array<int, list<TimeSpan>>  $wantedByArea  The spans wanted in each area, by the area's row key, each with its holder.
     * @param  list<int>  $except  The row keys of the sessions whose own areas are not counted, which a change of several sessions moves together; empty for none.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEverySession  Whether the person who saves may read every session, asked only where the other session is a draft or private; null to name every session.
     * @return ?Refusal A refusal with code `areaClash` naming the area, the other session, where it may be read, and its time; null for none.
     *
     * @throws \LogicException When a key names no area, which a session area's foreign key rules out.
     */
    public function areaClashes(array $wantedByArea, array $except, string $field, ?\Closure $readsEverySession = null): ?Refusal
    {
        $wantedByArea = array_filter($wantedByArea, static fn (array $wanted): bool => $wanted !== []);
        ksort($wantedByArea);
        foreach (array_keys($wantedByArea) as $areaKey) {
            if (! $this->areas->lockForUpdate($areaKey)) {
                throw new \LogicException('An event names an area that is on record.');
            }
        }
        foreach ($wantedByArea as $areaKey => $wanted) {
            $from = min(array_map(static fn (TimeSpan $span): \DateTimeImmutable => $span->start, $wanted));
            $until = max(array_map(static fn (TimeSpan $span): \DateTimeImmutable => $span->end, $wanted));
            $query = $this->connections->connection()->table('session_areas')
                ->join('sessions', 'sessions.id', '=', 'session_areas.session_id')
                ->where('session_areas.area_id', $areaKey)
                ->where('sessions.place_type', SessionPlaceType::Area->value)
                ->whereNull('sessions.canceled_at')
                ->whereRaw('COALESCE(session_areas.starts_at, sessions.starts_at) < ?', [CarbonImmutable::instance($until)->format('Y-m-d H:i:s.uP')])
                ->whereRaw('COALESCE(session_areas.ends_at, sessions.ends_at) > ?', [CarbonImmutable::instance($from)->format('Y-m-d H:i:s.uP')])
                ->orderBy('session_areas.id')
                ->selectRaw('sessions.id AS session_key, COALESCE(session_areas.starts_at, sessions.starts_at) AS held_from, COALESCE(session_areas.ends_at, sessions.ends_at) AS held_until');
            if ($except !== []) {
                $query->whereNotIn('sessions.id', $except);
            }
            $held = [];
            foreach ($query->get() as $row) {
                $held[] = new TimeSpan(CarbonImmutable::parse((string) $row->held_from)->toDateTimeImmutable(), CarbonImmutable::parse((string) $row->held_until)->toDateTimeImmutable(), (int) $row->session_key);
            }
            $clash = Spans::firstClash($wanted, $held);
            if ($clash !== null) {
                return $this->clashRefusal($areaKey, $clash[1], $field, $readsEverySession);
            }
        }

        return null;
    }

    /**
     * The refusal of a span wanted in an area at a time another holds it.
     *
     * @param  int  $areaKey  The area's row key.
     * @param  TimeSpan  $other  The span it clashes with, held by a session's row key, or by another span of the same change.
     * @param  string  $field  The field the refusal names.
     * @param  ?\Closure(): bool  $readsEverySession  Whether the person who saves may read every session; null to name every session.
     */
    private function clashRefusal(int $areaKey, TimeSpan $other, string $field, ?\Closure $readsEverySession): Refusal
    {
        $holders = $this->byKeys([$other->holder]);
        $titles = [];
        foreach ($this->rules->of($holders) as $key => $rules) {
            $titles[$key] = $rules->title;
        }
        $holder = $holders[0] ?? null;
        $hidden = $holder !== null && $readsEverySession !== null && ($holder->published_at === null || $holder->private) && ! $readsEverySession();
        $area = $this->areas->getByKeys([$areaKey])[$areaKey] ?? null;
        $what = match (true) {
            $hidden => 'another event',
            isset($titles[$other->holder]) => $titles[$other->holder],
            default => 'another of these events',
        };
        $words = ($area === null ? 'That area' : $area->name).' is held then by '.$what.', from '.$this->shown($other->start).' to '.$this->shown($other->end).'.';

        return new Refusal(RefusalCode::AreaClash, $words, 'An event overlaps another the area is held for: '.$words, [$field => $words]);
    }

    /**
     * A session by its public id; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Session
    {
        return Session::query()->where('public_id', $publicId)->first();
    }

    /**
     * Sessions by their row keys, in the order given.
     *
     * @param  list<int>  $keys  The row keys.
     * @return list<Session>
     */
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = Session::query()->whereKey($keys)->get()->keyBy('id')->all();

        return array_values(array_filter(array_map(static fn (int $key): ?Session => $found[$key] ?? null, $keys)));
    }

    /**
     * The areas each of some sessions books, in the order named, in one statement however many sessions there
     * are, kept for a request that only reads.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<BookedArea>> By the sessions' row keys; a session that books none is left out.
     */
    public function areasOf(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Session $session): int => $session->id, $sessions)));

        return $this->memo->many(self::class.'::areasOf', $keys, function (array $missing): array {
            $areas = [];
            $rows = $this->connections->connection()->table('session_areas')
                ->whereIn('session_id', $missing)
                ->orderBy('session_id')
                ->orderBy('position')
                ->get(['session_id', 'area_id', 'starts_at', 'ends_at']);
            foreach ($rows as $row) {
                $areas[(int) $row->session_id][] = new BookedArea(
                    (int) $row->area_id,
                    $row->starts_at === null ? null : CarbonImmutable::parse((string) $row->starts_at)->toDateTimeImmutable(),
                    $row->ends_at === null ? null : CarbonImmutable::parse((string) $row->ends_at)->toDateTimeImmutable(),
                );
            }

            return $areas;
        });
    }

    /**
     * A session's times as they stand: its span, held by its row key, and the areas it books.
     *
     * @param  Session  $session  The session.
     */
    public function timesOf(Session $session): SessionTimes
    {
        return new SessionTimes(new TimeSpan($session->starts_at->toDateTimeImmutable(), $session->ends_at->toDateTimeImmutable(), $session->id), $this->areasOf([$session])[$session->id] ?? []);
    }

    /**
     * The calendar place's area of some sessions (EVT-25): the first area each books.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, int> The area's row key by the session's row key; a session in no area, or that books none, is left out.
     */
    public function firstAreasOf(array $sessions): array
    {
        $sessions = array_values(array_filter($sessions, static fn (Session $session): bool => $session->place_type === SessionPlaceType::Area));
        $first = [];
        foreach ($this->areasOf($sessions) as $sessionKey => $named) {
            $first[$sessionKey] = $named[0]->areaKey;
        }

        return $first;
    }

    /**
     * A session's own facts as they stand: its program, whether it is private, its note and its terms.
     *
     * @param  Session  $session  The session.
     */
    public function getDetails(Session $session): SessionDetails
    {
        return new SessionDetails(
            $session->program_id,
            $session->private,
            $session->note,
            $session->cancel_seconds_before,
            $session->cancellation_fee_percent,
            $session->registration_closes_seconds_before,
            $session->guest_limit,
            $session->waitlist_mode,
        );
    }

    /**
     * What an event is and who can come, as it is read now: a class's from its program ({@see SessionRules}).
     *
     * @param  Session  $session  The session.
     */
    public function rulesOf(Session $session): SessionRuleSet
    {
        return $this->rules->one($session);
    }

    /**
     * How a person comes to a session: its program's, read at this moment, never stored on the session
     * (EVT-28, P6).
     *
     * @param  Session  $session  The session.
     */
    public function registrationOf(Session $session): SessionRegistration
    {
        return $this->rulesOf($session)->program->registration;
    }

    /**
     * What each of some sessions is and who can come, as {@see rulesOf()} reads one, read for them all at once,
     * in a number of statements that does not grow with them.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionRuleSet> By the sessions' row keys.
     */
    public function rulesOfEach(array $sessions): array
    {
        return $this->rules->of($sessions);
    }

    /**
     * Who a session is for: its program's, or what it ran at once recorded.
     *
     * @param  Session  $session  The session.
     */
    public function audienceOf(Session $session): ProgramAudience
    {
        return $this->rules->one($session)->whoCanCome->audience;
    }

    /**
     * Whether a session has started: its start is now or past.
     *
     * @param  Session  $session  The session.
     */
    public function hasStarted(Session $session): bool
    {
        return $session->starts_at <= $this->days->now();
    }

    /**
     * Whether a session is over: its end is now or past.
     *
     * @param  Session  $session  The session.
     */
    public function isOver(Session $session): bool
    {
        return $session->ends_at <= $this->days->now();
    }

    /**
     * A session's place as it is stored; null for none.
     *
     * @param  Session  $session  The session.
     */
    public static function storedPlace(Session $session): ?SessionPlace
    {
        return $session->place_type === null ? null : new SessionPlace($session->place_type, $session->online_link, $session->place_words);
    }

    /**
     * The refusal of a reference that names nothing on record, or something retired.
     *
     * @param  string  $field  The field.
     * @param  string  $why  What is wrong with it.
     */
    public static function unknown(string $field, string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', "{$field} names nothing on record that is in use.", [$field => $why]);
    }

    /**
     * The refusal of a change to a canceled session.
     */
    public static function canceled(): Refusal
    {
        return new Refusal(RefusalCode::SessionCanceled, 'This event was canceled, and changes no more.', 'The event was canceled.');
    }

    /**
     * The refusal of a change to a session that is over.
     */
    public static function ended(): Refusal
    {
        return new Refusal(RefusalCode::SessionEnded, 'This event is over.', 'The event has ended.');
    }

    /**
     * A session's length: its end less its start, in seconds.
     *
     * @param  Session  $session  The session.
     */
    public static function lengthOf(Session $session): int
    {
        return $session->ends_at->getTimestamp() - $session->starts_at->getTimestamp();
    }

    /**
     * A moment as an admin reads it: the day and time where the organization is.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private function shown(\DateTimeImmutable $moment): string
    {
        return $this->days->local($moment)->format('Y-m-d H:i');
    }

    /**
     * The facts a new session of a program starts from with nothing to fill it: not private, stating no terms of its own.
     *
     * @param  int  $programKey  The row key of its program.
     */
    private function blank(int $programKey): SessionDetails
    {
        return new SessionDetails($programKey, false, null);
    }

    /**
     * The facts a new session started from a previous one takes (EVT-15): everything of the previous session's
     * own but its note, which is for that one session, and how its waiting list works, which a new session
     * takes from the organization's default unless it is sent (EVT-31).
     *
     * @param  Session  $from  The previous session.
     */
    private function startedFrom(Session $from): SessionDetails
    {
        $facts = $this->getDetails($from);

        return new SessionDetails($facts->programKey, $facts->private, null, $facts->cancelSecondsBefore, $facts->cancellationFeePercent, $facts->registrationClosesSecondsBefore, $facts->guestLimit);
    }

    /**
     * The facts of a session of a program: the program named, and what is the session's own kept. Of the
     * program, only the terms its sessions start with are copied, exactly as it states them, null where it
     * follows the organization's setting, as the session's own (EVT-1, EVT-7), which a later change of the
     * program's changes nothing of; its rules, pricing levels, length and seats are read from it.
     *
     * @param  SessionDetails  $base  The facts so far.
     * @param  ProgramDetails  $program  The program.
     * @param  bool  $takesTerms  Whether the program's terms are copied: for a new session, and not for one started from another, which keeps the terms it copies.
     */
    private static function fromProgram(SessionDetails $base, ProgramDetails $program, bool $takesTerms = true): SessionDetails
    {
        $terms = $program->terms;

        return new SessionDetails($program->key, $base->private, $base->note, $takesTerms ? $terms->cancelSecondsBefore : $base->cancelSecondsBefore,
            $takesTerms ? $terms->cancellationFeePercent : $base->cancellationFeePercent, $takesTerms ? $terms->registrationClosesSecondsBefore : $base->registrationClosesSecondsBefore, $base->guestLimit, $base->waitlistMode);
    }

    /**
     * The facts after what was sent, checked.
     *
     * @param  SessionDetails  $base  The facts before.
     * @param  SessionInput  $input  What was sent.
     * @param  ?SessionDetails  $current  The session's facts as they stand, for a change: a retired program it
     *                                    names already is kept; null for a new session.
     * @param  ?Session  $session  The session changed, for whether its program may change; null for a new session.
     * @return SessionDetails|Refusal The refusals of {@see create()} and {@see change()} for its facts.
     */
    private function applied(SessionDetails $base, SessionInput $input, ?SessionDetails $current, ?Session $session = null): SessionDetails|Refusal
    {
        $programKey = $base->programKey;
        $program = null;
        if ($input->has('programId')) {
            $program = $input->programId === null ? null : $this->programs->find($input->programId);
            if ($program === null || ($program->retired && $program->key !== $current?->programKey)) {
                return self::unknown('programId', 'No program in use has that id.');
            }
            $programKey = $program->key;
        }
        if ($session !== null && $programKey !== $current?->programKey && $session->published_at !== null) {
            return new Refusal(RefusalCode::ProgramFixed, 'A session\'s program changes only before it is published.', 'The session is published, so its program is fixed.', ['programId' => 'It is published, so its program stays as it is.']);
        }
        if ($session !== null && $programKey !== $current?->programKey && $session->recorded_at !== null) {
            return new Refusal(RefusalCode::ProgramFixed, 'A session that is over keeps its program.', 'The session is over and keeps what it ran at, so its program is fixed.', ['programId' => 'It is over, so its program stays as it is.']);
        }
        $program ??= $this->programs->getByKeys([$programKey])[$programKey] ?? null;
        if ($program === null) {
            return self::unknown('programId', 'No program in use has that id.');
        }
        $settled = new SessionDetails(
            $programKey,
            $input->has('private') && $input->private !== null ? $input->private : $base->private,
            $input->has('note') ? ($input->note === null || trim($input->note) === '' ? null : $input->note) : $base->note,
            $input->has('cancelSecondsBefore') ? $input->cancelSecondsBefore : $base->cancelSecondsBefore,
            $input->has('cancellationFeePercent') ? $input->cancellationFeePercent : $base->cancellationFeePercent,
            $input->has('registrationClosesSecondsBefore') ? $input->registrationClosesSecondsBefore : $base->registrationClosesSecondsBefore,
            $input->has('guestLimit') && $input->guestLimit !== null ? $input->guestLimit : $base->guestLimit,
            $input->has('waitlistMode') ? $input->waitlistMode : $base->waitlistMode,
        );
        // Guests are judged only where the change itself asks for some (R569): the stored number is what the
        // admin asked, and the limit in force is derived ({@see GuestRule::limitOf()}), so a change that does
        // not send it is never refused for what stands in the way of guests.
        if ($input->has('guestLimit') && ($input->guestLimit ?? 0) > 0 && $settled->guestLimit > 0) {
            $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
            $audience = $program->whoCanCome->audience;
            $prices = [];
            foreach (array_values(array_filter($program->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired)) as $place => $level) {
                [$member, $nonmember, $materials] = SessionDetails::pricesOf($program->registration, $settled->private, $audience, $currency, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee);
                $field = PricingLevels::FIELD.'.'.$place;
                $prices = [...$prices, $field.'.memberPrice' => $member, $field.'.nonmemberPrice' => $nonmember, $field.'.materialsFee' => $materials];
            }
            $inTheWay = GuestRule::inTheWay(
                $program->registration,
                $prices,
                $program->agreementsAsked,
                $program->whoCanCome->ageLines,
                $this->certifications->requiredOf([$program->key]) !== [],
            );
            if ($inTheWay !== []) {
                return new Refusal(RefusalCode::GuestsNotAllowed, 'Guests come only to a session registered for here, with nothing to pay, no agreements asked, no certification required, and open to every age alone.', 'The session as it would stand takes no guests: '.implode(', ', array_keys($inTheWay)).'.', ['guestLimit' => 'Set it to 0, or change what stands in the way on the program.', ...$inTheWay]);
            }
        }

        return $settled;
    }

    /**
     * Take the areas a session names for update before they are read, after the session's own row, in row-key
     * order, so a save that puts a session in an area being retired waits for the retiring and then reads the
     * area retired (ACC-29). An area not on record takes no lock.
     *
     * @param  list<BookedAreaInput>  $areas  The areas as sent.
     */
    private function holdNamedAreas(array $areas): void
    {
        $keys = [];
        foreach ($areas as $area) {
            $found = $this->areas->find($area->areaId);
            if ($found !== null) {
                $keys[$found->key] = $found->key;
            }
        }
        ksort($keys);
        foreach ($keys as $key) {
            $this->areas->lockForUpdate($key);
        }
    }

    /**
     * A place as sent, resolved.
     *
     * @param  SessionPlaceInput  $place  The place.
     */
    private static function placeOf(SessionPlaceInput $place): SessionPlace
    {
        return new SessionPlace($place->type, $place->type === SessionPlaceType::Online ? $place->onlineLink : null, $place->type === SessionPlaceType::Elsewhere ? $place->words : null);
    }

    /**
     * A session's times with its areas resolved (EVT-25): a session in areas names one or more, a session of
     * another place, or of none, names none; a part is given whole or not at all, and lies inside the session;
     * parts may overlap, need not fill the session, and an area may be named twice. An area not on record, or
     * retired, is refused, unless the session books it already.
     *
     * @param  TimeSpan  $span  Its start and end.
     * @param  list<BookedAreaInput>  $sent  The areas as sent, whose order names the field at fault.
     * @param  ?SessionPlaceType  $type  The type of the session's place; null for none yet.
     * @param  list<int>  $held  The row keys of the areas the session books already.
     * @return SessionTimes|Refusal A refusal: `invalidArgument` naming `areas`, or a part's `startsAt` or
     *                              `endsAt`; `unknownReference` naming an area's `areaId`.
     */
    private function plannedOf(TimeSpan $span, array $sent, ?SessionPlaceType $type, array $held): SessionTimes|Refusal
    {
        if ($type === SessionPlaceType::Area && $sent === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        if ($type !== SessionPlaceType::Area && $sent !== []) {
            return StandardRefusals::invalidArgument(['areas' => 'Only an event held in an area names areas.']);
        }
        $found = [];
        $areas = [];
        foreach ($sent as $position => $area) {
            $field = "areas.{$position}";
            if (($area->startsAt === null) !== ($area->endsAt === null)) {
                return StandardRefusals::invalidArgument([$field.($area->startsAt === null ? '.startsAt' : '.endsAt') => 'Give both the start and the end of the part, or neither for the whole event.']);
            }
            if ($area->startsAt !== null && $area->endsAt !== null) {
                if ($area->endsAt <= $area->startsAt) {
                    return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends after it starts.']);
                }
                if ($area->startsAt < $span->start) {
                    return StandardRefusals::invalidArgument([$field.'.startsAt' => 'A part starts inside its event.']);
                }
                if ($area->endsAt > $span->end) {
                    return StandardRefusals::invalidArgument([$field.'.endsAt' => 'A part ends inside its event.']);
                }
            }
            $facts = $found[$area->areaId] ??= $this->areas->find($area->areaId) ?? false;
            if ($facts === false || ($facts->retired && ! in_array($facts->key, $held, true))) {
                return self::unknown("{$field}.areaId", 'No area that is not retired has that id.');
            }
            $areas[] = new BookedArea($facts->key, $area->startsAt, $area->endsAt);
        }

        return new SessionTimes($span, $areas);
    }

    /**
     * The areas a previous session books, each for the whole of a new session's span (EVT-25, EVT-15).
     *
     * @param  TimeSpan  $span  The new session's start and end.
     * @param  Session  $from  The previous session.
     * @return SessionTimes|Refusal A refusal: `invalidArgument` naming `areas` where it books none;
     *                              `unknownReference` naming `areas` where one is retired.
     */
    private function areasCopied(TimeSpan $span, Session $from): SessionTimes|Refusal
    {
        $keys = array_map(static fn (BookedArea $area): int => $area->areaKey, $this->areasOf([$from])[$from->id] ?? []);
        if ($keys === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        foreach ($this->areas->getByKeys($keys) as $area) {
            if ($area->retired) {
                return self::unknown('areas', 'An area the previous event is held in is retired: send areas.');
            }
        }

        return new SessionTimes($span, array_map(static fn (int $key): BookedArea => new BookedArea($key), $keys));
    }

    /**
     * Write a session's areas whole, in the order named: its rows are removed and written again, so their
     * order never trips the unique position.
     *
     * @param  Session  $session  The session, saved.
     * @param  list<BookedArea>  $areas  Its areas.
     */
    private static function writeAreas(Session $session, array $areas): void
    {
        foreach (SessionArea::query()->where('session_id', $session->id)->orderBy('position')->get()->all() as $row) {
            $row->delete();
        }
        foreach ($areas as $index => $area) {
            (new SessionArea([
                'session_id' => $session->id,
                'area_id' => $area->areaKey,
                'position' => $index + 1,
                'starts_at' => $area->startsAt === null ? null : CarbonImmutable::instance($area->startsAt),
                'ends_at' => $area->endsAt === null ? null : CarbonImmutable::instance($area->endsAt),
            ]))->save();
        }
    }

    /**
     * A session's start and end: its end as sent, else its start and the length given.
     *
     * @param  SessionTimesInput  $times  Its times as sent.
     * @param  ?int  $lengthSeconds  The length an end left out takes: its program's, else a previous session's; null for none.
     * @return TimeSpan|Refusal A refusal with code `invalidArgument` naming `endsAt` for an end left out with no length, or one not after the start.
     */
    private function spanOf(SessionTimesInput $times, ?int $lengthSeconds): TimeSpan|Refusal
    {
        $end = $times->endsAt;
        if ($end === null) {
            if ($lengthSeconds === null) {
                return StandardRefusals::invalidArgument(['endsAt' => 'Give its end: its program has no length to take it from.']);
            }
            $end = $times->startsAt->modify("+{$lengthSeconds} seconds");
        }
        if ($end <= $times->startsAt) {
            return StandardRefusals::invalidArgument(['endsAt' => 'A session ends after it starts.']);
        }

        return new TimeSpan($times->startsAt, $end);
    }

    /**
     * Write a session's own facts onto its row, unsaved; one recorded keeps its program.
     *
     * @param  Session  $session  The session.
     * @param  SessionDetails  $facts  Its facts.
     */
    private function writeDetails(Session $session, SessionDetails $facts): void
    {
        $session->fill([
            ...($session->recorded_at !== null ? [] : ['program_id' => $facts->programKey]),
            'private' => $facts->private,
            'note' => $facts->note,
            'cancel_seconds_before' => $facts->cancelSecondsBefore,
            'cancellation_fee_percent' => $facts->cancellationFeePercent,
            'registration_closes_seconds_before' => $facts->registrationClosesSecondsBefore,
            'guest_limit' => $facts->guestLimit,
            'waitlist_mode' => $facts->waitlistMode,
        ]);
    }

    /**
     * Put a session's place on its record, unsaved.
     *
     * @param  Session  $session  The session.
     * @param  ?SessionPlace  $place  Its place; null for none.
     */
    private static function writePlace(Session $session, ?SessionPlace $place): void
    {
        $session->fill(['place_type' => $place?->type, 'online_link' => $place?->onlineLink, 'place_words' => $place?->words]);
    }

    /**
     * Put the three columns of what a session's registrations open on its record, unsaved.
     *
     * @param  Session  $session  The session.
     * @param  SessionAccess  $access  What they open.
     */
    private static function writeAccess(Session $session, SessionAccess $access): void
    {
        $session->fill([
            'access_starts_before_seconds' => $access->startsBeforeSeconds,
            'access_ends_after_seconds' => $access->endsAfterSeconds,
            'instructor_first_at_outside_doors' => $access->instructorFirstAtOutsideDoors,
        ]);
    }

    /**
     * Tell the access part of the places a session keeps unlocked, as its arrangements stood before and after
     * a change, once for the save (HW-7, EVT-39): its hardware is told at once, and the moments up to the
     * clock's next look are queued.
     *
     * @param  SessionAccess  ...$arrangements  The arrangements, before and after.
     */
    private function unlocksChanged(SessionAccess ...$arrangements): void
    {
        $areaKeys = [];
        $toolKeys = [];
        foreach ($arrangements as $access) {
            foreach (array_keys($access->unlockSeconds) as $key) {
                $areaKeys[$key] = $key;
            }
            foreach (array_keys($access->toolUnlockSeconds) as $key) {
                $toolKeys[$key] = $key;
            }
        }
        $this->unlockChanges->handleChange(array_values($areaKeys), array_values($toolKeys));
    }

    /**
     * Write the places a session's registrations open, whole: each named given a row, an area's row given
     * how long its door is kept unlocked, a tool's row given whether it waits, and each other's row
     * removed. A row that does not change is not written.
     *
     * @param  Session  $session  The session, saved.
     * @param  SessionAccess  $access  What they open from now.
     */
    private function writeAccessPlaces(Session $session, SessionAccess $access): void
    {
        $hadAreas = [];
        foreach (SessionAccessArea::query()->where('session_id', $session->id)->get()->all() as $row) {
            if (! in_array($row->area_id, $access->areaKeys, true)) {
                $row->delete();

                continue;
            }
            $hadAreas[] = $row->area_id;
            $row->unlock_seconds = $access->unlockSeconds[$row->area_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($access->areaKeys as $key) {
            if (! in_array($key, $hadAreas, true)) {
                (new SessionAccessArea(['session_id' => $session->id, 'area_id' => $key, 'unlock_seconds' => $access->unlockSeconds[$key] ?? null]))->save();
            }
        }
        $tools = $access->tools;
        foreach (SessionAccessTool::query()->where('session_id', $session->id)->get()->all() as $row) {
            if (! array_key_exists($row->tool_id, $tools)) {
                $row->delete();

                continue;
            }
            $row->instructor_first = $tools[$row->tool_id];
            $row->unlock_seconds = $access->toolUnlockSeconds[$row->tool_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
            unset($tools[$row->tool_id]);
        }
        foreach ($tools as $key => $instructorFirst) {
            (new SessionAccessTool(['session_id' => $session->id, 'tool_id' => $key, 'instructor_first' => $instructorFirst, 'unlock_seconds' => $access->toolUnlockSeconds[$key] ?? null]))->save();
        }
    }

    /**
     * The fields whose value changes, by the API's names.
     *
     * @param  SessionDetails  $before  The facts before.
     * @param  SessionDetails  $after  The facts after.
     * @return list<string>
     */
    private static function changedFields(SessionDetails $before, SessionDetails $after): array
    {
        $changed = [
            'programId' => $before->programKey !== $after->programKey,
            'private' => $before->private !== $after->private,
            'note' => $before->note !== $after->note,
            'terms' => $before->cancelSecondsBefore !== $after->cancelSecondsBefore || $before->cancellationFeePercent !== $after->cancellationFeePercent,
            'registrationClosesSecondsBefore' => $before->registrationClosesSecondsBefore !== $after->registrationClosesSecondsBefore,
            'guestLimit' => $before->guestLimit !== $after->guestLimit,
            'waitlistMode' => $before->waitlistMode !== $after->waitlistMode,
        ];

        return array_keys(array_filter($changed));
    }

    /**
     * The refusal of a private session published, or a published one made private.
     *
     * @param  string  $words  What the person reads.
     * @param  string  $field  The field at fault.
     */
    private static function privateNotPublished(string $words, string $field): Refusal
    {
        return new Refusal(RefusalCode::PrivateNotPublished, $words, 'A private event is never published, and a published event is never made private.', [$field => $words]);
    }

    /**
     * A session locked for a change, read again under the lock.
     *
     * @param  Session  $session  The session.
     */
    private static function lock(Session $session): Session
    {
        return Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
    }
}
