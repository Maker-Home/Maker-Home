<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Reference;
use App\Jobs\Sessions\SendSessionScheduledNotice;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedulingRefused;
use App\Support\Sessions\SessionTimesInput;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An instructor of a program schedules a session of it themselves, from the member's side (docs/design.md
 * EVT-11, POR-12, EVT-1, EVT-25, CERT-11). Whether the caller may is the permission function's, through
 * the relationship `programInstructor`; this is what follows.
 *
 * What the form needs: the programs the person may schedule ({@see ProgramInstructorList::listSchedulablePrograms()}), each
 * with its length where the program states one, and the areas a class may be held in.
 *
 * Scheduling makes the class as an admin's making of a session of that program does ({@see SessionRepository::create()}),
 * everything of the program's taken from the program and nothing else stated: no price, seats, audience or
 * terms of its own. It is held in the areas named, at the start and end sent; a double booking of the area is
 * answered `areaClash` until the caller says to save it anyway, as for anyone who schedules. The caller is
 * its one instructor ({@see SessionInstructors::set()}), and it is published in the same transaction as an
 * admin's publishing does it ({@see SessionRepository::publish()}), with the hook that follows. A refusal part way
 * undoes the whole call ({@see SessionSchedulingRefused}). The events role is told by a job pushed in that
 * transaction ({@see SessionScheduledNotice}). Each write is audited with the caller as who did it, as the
 * request's actor is. Nothing here moves or cancels a class.
 *
 * What an instructor schedules is bounded, since a class opens doors and tools to the people registered
 * for as long as it lasts (EVT-34): the program's length stands where it states one, so an end sent must
 * be the start and that length; otherwise a class is at most {@see LONGEST_SECONDS} long; and it starts at
 * most {@see MOST_DAYS_AHEAD} days ahead. How many a
 * person schedules in a day is the rate limit class `sessionScheduling`, which counts each class made, in
 * the transaction that makes it and once that commits ({@see MadeLimit}): a call refused for any reason
 * costs nothing. An admin's making of a class is bounded by none of it.
 */
final readonly class SessionScheduling
{
    /** The longest a class an instructor schedules is, in seconds, where its program states no length. */
    public const int LONGEST_SECONDS = 43_200;

    /** The most days ahead a class an instructor schedules starts. */
    public const int MOST_DAYS_AHEAD = 365;

    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction scheduling runs in. Its default connection is asked at each call.
     * @param  SessionRepository  $sessions  Makes and publishes the class.
     * @param  SessionInstructors  $instructors  Names its instructor.
     * @param  ProgramInstructorList  $programInstructors  The programs a person may schedule.
     * @param  ProgramRepository  $programs  Each program's name and length.
     * @param  AreaRepository  $areas  The areas a class may be held in.
     * @param  SessionDays  $days  The moment now.
     * @param  Dispatcher  $jobs  Pushes the notice to the events role.
     * @param  MadeLimit  $made  Counts each class made against the person's number a day.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRepository $sessions,
        private SessionInstructors $instructors,
        private ProgramInstructorList $programInstructors,
        private ProgramRepository $programs,
        private AreaRepository $areas,
        private SessionDays $days,
        private Dispatcher $jobs,
        private MadeLimit $made,
    ) {}

    /**
     * The programs a person may schedule, by name; none for a person on no program's list.
     *
     * @param  Person  $person  The person.
     * @return list<ProgramDetails>
     */
    public function programsOf(Person $person): array
    {
        $keys = $this->programInstructors->listSchedulablePrograms($person->id);
        if ($keys === []) {
            return [];
        }
        $found = $this->programs->getByKeys($keys);

        return array_values(array_filter(array_map(static fn (int $key): ?ProgramDetails => $found[$key] ?? null, $keys)));
    }

    /**
     * The areas a class may be held in, by name; none for a person who may schedule no program, who is
     * offered nothing to hold one in.
     *
     * @param  list<ProgramDetails>  $programs  The programs the person may schedule.
     * @return list<Reference>
     */
    public function areasFor(array $programs): array
    {
        return $programs === [] ? [] : $this->areas->listAllOffered();
    }

    /**
     * Schedule a session of a program, published at once, with the instructor as its one instructor.
     *
     * @param  Person  $instructor  Who schedules it, on the program's list of instructors.
     * @param  Program  $program  The program.
     * @param  SessionTimesInput  $times  Its start, its end where the program states no length, and the areas it books.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it names is held.
     * @param  ?\Closure(): bool  $readsEverySession  Whether the instructor may read every event, asked only of a double booking with a draft or a private event, whose title is then named; null to name every event.
     * @return Session|Refusal|RefusalResponse A refusal: `overLimit` past the person's number a day;
     *                                         `invalidArgument` naming `areas` for none named, and `startsAt` for a start before now, or more
     *                                         than a year ahead, and naming `endsAt` for an end sent where the program states
     *                                         another length, or a class longer than twelve hours where it states none; or
     *                                         what {@see SessionRepository::create()} refuses of a class (`unknownReference` naming
     *                                         `programId` for a retired program, or an `areaId` for an area not on record or
     *                                         retired; `invalidArgument` for an end left out with no length to take it from,
     *                                         no area named, or a part outside the class; `areaClash`); `sessionIncomplete`
     *                                         where the program lacks what publishing needs; or `notProgramInstructor` for a
     *                                         caller taken off the list meanwhile.
     */
    public function schedule(Person $instructor, Program $program, SessionTimesInput $times, bool $allowDoubleBooking, ?\Closure $readsEverySession = null): Session|Refusal|RefusalResponse
    {
        if ($times->areas === []) {
            return StandardRefusals::invalidArgument(['areas' => 'Name the area it is held in.']);
        }
        $early = $this->outOfBounds($program->id, $times);
        if ($early !== null) {
            return $early;
        }
        $details = $this->programs->getByKeys([$program->id])[$program->id] ?? null;
        if ($details === null || $details->retired) {
            return SessionRepository::unknown('programId', 'No program in use has that id.');
        }
        $over = $this->made->checkMade(RateLimitClass::SessionScheduling, $instructor->publicId());
        if ($over !== null) {
            return $over;
        }
        try {
            return $this->connections->connection()->transaction(function () use ($instructor, $details, $times, $allowDoubleBooking, $readsEverySession): Session|Refusal {
                $session = $this->sessions->create($details, new SessionInput([]), null, new SessionPlaceInput(SessionPlaceType::Area), $times, $allowDoubleBooking, $readsEverySession);
                if ($session instanceof Refusal) {
                    return $session;
                }
                $named = $this->instructors->set($session, [$instructor]);
                if ($named instanceof Refusal) {
                    throw new SessionSchedulingRefused($named);
                }
                $published = $this->sessions->publish($session);
                if ($published instanceof Refusal) {
                    throw new SessionSchedulingRefused($published);
                }
                $this->jobs->dispatch(new SendSessionScheduledNotice($published->public_id, $instructor->public_id));
                $this->made->countMade(RateLimitClass::SessionScheduling, $instructor->publicId());

                return $published;
            });
        } catch (SessionSchedulingRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The refusal of times past what an instructor may schedule, naming the field at fault; null where they
     * are within it: a start before now, or one past {@see beyondBounds()}. Scheduling a class asks it, and
     * so does an instructor's request to move one, which keeps the start the class has already without
     * asking that it be later than now.
     *
     * @param  ?int  $programKey  The row key of the class's program; null for an event of none, which states no length.
     * @param  SessionTimesInput  $times  The start, the end where sent, and the areas.
     * @param  bool  $startKept  Whether the start is the one the class has already, which may lie in the past.
     */
    public function outOfBounds(?int $programKey, SessionTimesInput $times, bool $startKept = false): ?Refusal
    {
        $now = $this->days->now();
        if (! $startKept && $times->startsAt <= $now) {
            return StandardRefusals::invalidArgument(['startsAt' => 'The start time must be in the future.'], 'The class starts before now.');
        }

        return self::beyondBounds($times, $programKey === null ? null : $this->programs->getByKeys([$programKey])[$programKey] ?? null, $now);
    }

    /**
     * The refusal of times past what an instructor may schedule, naming its field; null where they are
     * within it: an end sent where the program states a length that is not the start and that length, a
     * class longer than {@see LONGEST_SECONDS} where it states none, or a start more than
     * {@see MOST_DAYS_AHEAD} days ahead. An end that is the start and the program's length is taken, as one
     * left out is, so a form that could not know to leave it out is refused only where it is wrong.
     *
     * @param  SessionTimesInput  $times  The start, the end where sent, and the areas.
     * @param  ?ProgramDetails  $program  The class's program, whose length stands where it states one; null for none.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    private static function beyondBounds(SessionTimesInput $times, ?ProgramDetails $program, \DateTimeImmutable $now): ?Refusal
    {
        $latest = $now->modify('+'.self::MOST_DAYS_AHEAD.' days');
        $lengthSeconds = $program?->lengthSeconds;
        if ($times->startsAt > $latest) {
            return StandardRefusals::invalidArgument(['startsAt' => 'A class you schedule starts at most a year ahead.'], 'The class starts more than '.self::MOST_DAYS_AHEAD.' days ahead.');
        }
        $seconds = $times->endsAt === null ? null : $times->endsAt->getTimestamp() - $times->startsAt->getTimestamp();
        if ($seconds !== null && $program !== null && $lengthSeconds !== null && $seconds !== $lengthSeconds) {
            return StandardRefusals::invalidArgument(['endsAt' => "A class of {$program->name} is ".self::lengthWords($lengthSeconds).' long.'], 'The program states a length, and the end sent is not the start and that length.');
        }
        if ($seconds !== null && $seconds > self::LONGEST_SECONDS) {
            return StandardRefusals::invalidArgument(['endsAt' => 'A class you schedule is at most twelve hours long.'], 'The class is longer than '.self::LONGEST_SECONDS.' seconds.');
        }

        return null;
    }

    /**
     * A length in hours and minutes, as a person reads it: "3 hours", "1 hour 30 minutes".
     *
     * @param  int  $seconds  The length.
     */
    private static function lengthWords(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours.($hours === 1 ? ' hour' : ' hours');
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return implode(' ', $parts);
    }
}
