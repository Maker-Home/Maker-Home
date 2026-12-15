<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Demand\Demand;
use App\Services\SessionRequests\SessionRequestReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where it is worked out whether a program or a class needs a teacher (docs/design.md EVT-18,
 * W-51, P6), so an offer, the lists' filters, the queue and the job that announces it all ask the same
 * rule, and nothing of it is stored.
 *
 * A program needs a teacher while it is not retired, the people who want it are at or over the threshold
 * and no session of it is coming, as {@see Demand} decides it. A class needs a teacher while it is a
 * coming class of a program, as {@see SessionRequestReader::comingClasses()} decides it, and nobody is named
 * to teach it.
 */
final readonly class TeacherNeeds
{
    /**
     * @param  Demand  $demand  Whether a program needs a teacher.
     * @param  SessionRequestReader  $sessionRequests  The coming sessiones.
     */
    public function __construct(
        private Demand $demand,
        private SessionRequestReader $sessionRequests,
    ) {}

    /**
     * Whether a program needs a teacher now.
     *
     * @param  Program  $program  The program.
     */
    public function programNeedsOne(Program $program): bool
    {
        return $program->retired_at === null && ($this->demand->of([$program])[$program->id] ?? null)?->needsTeacher === true;
    }

    /**
     * The programs that need a teacher, by name, with since when.
     *
     * @param  ?string  $publicId  Only the program of this id; null for every one.
     * @return list<array{program: Program, since: \DateTimeImmutable}>
     */
    public function programs(?string $publicId = null): array
    {
        return $this->demand->needingTeacher($publicId);
    }

    /**
     * Whether a class needs a teacher now.
     *
     * @param  Session  $session  The class.
     */
    public function classNeedsOne(Session $session): bool
    {
        return $this->classes()->where('sessions.id', $session->id)->exists();
    }

    /**
     * The classes that need a teacher, as a query a list can also narrow by.
     *
     * @return Builder<Session>
     */
    public function classes(): Builder
    {
        return $this->sessionRequests->comingClasses()->whereNotExists(static function (QueryBuilder $named): void {
            $named->selectRaw('1')->from('session_instructors')->whereColumn('session_instructors.session_id', 'sessions.id');
        });
    }

    /**
     * Narrow a query of events to the classes that need a teacher, or to the events that do not, in the
     * query itself so that its pages stay whole.
     *
     * @param  QueryBuilder  $sessions  A query over `events`.
     * @param  bool  $needsTeacher  Only those that need one, or only those that do not.
     */
    public function narrowSessions(QueryBuilder $sessions, bool $needsTeacher): void
    {
        $needing = $this->classes()->select('sessions.id')->toBase();
        $needsTeacher ? $sessions->whereIn('sessions.id', $needing) : $sessions->whereNotIn('sessions.id', $needing);
    }

    /**
     * When a session starts.
     *
     * @param  Session  $session  The class.
     */
    public function firstStart(Session $session): \DateTimeImmutable
    {
        return $session->starts_at->toDateTimeImmutable();
    }
}
