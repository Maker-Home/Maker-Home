<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Courses\CourseStudents;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\Teaching;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Courses\RosterScope;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;
use App\Services\Certifications\CertificationStandings;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\StandingCandidates;
use App\Support\Courses\StudentSet;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whom a course's instructors see (docs/design.md EVT-1, PRM-15), the one rule of {@see CourseStudents}:
 * the people registered for the classes an instructor teaches now, by a registration that holds a seat
 * (awaiting payment or confirmed), never one canceled, which the roster may still list for its own facts;
 * and, for a course not retired whose roster scope is `notCompleted` and that grants a certification not
 * deleted, whose list of instructors the instructor is
 * on, every member in good standing, or pending only because their paid first term waits for a course (MEM-24),
 * who lacks, counting now, one of the certifications it grants. A holding counts as the doors count one: not
 * revoked, with a grant, current or due for renewal. Standing is the memberships part's answer, worked out when
 * asked; good and such a wait alone count, never grace. Of those not registered, only the people good standing
 * could hold for ({@see StandingCandidates}), whose spans with no end take in a first term that waits, are
 * candidates, so a list asks standing of no more than they.
 *
 * It asks nothing of who may see whom: it reads the records and nothing of a caller, so the permission
 * function asks it with no cycle between them.
 */
final readonly class CourseStudentSets implements CourseStudents
{
    /**
     * @param  ConnectionResolverInterface  $connections  The queries. Its default connection is asked at each use.
     * @param  Teaching  $teaching  The classes an instructor teaches now.
     * @param  CourseInstructorList  $instructors  The courses on whose list of instructors a person is.
     * @param  MembershipStatuses  $standings  Who is in good standing now.
     * @param  CertificationStandings  $certificationStandings  Which holdings count.
     * @param  MembershipDays  $days  The organization's today, for which holdings count.
     * @param  RosterScopeColumn  $scopeColumn  Whether a course keeps its roster scope yet.
     * @param  StandingCandidates  $standingCandidates  The people good standing could hold for.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Teaching $teaching,
        private CourseInstructorList $instructors,
        private MembershipStatuses $standings,
        private CertificationStandings $certificationStandings,
        private MembershipDays $days,
        private RosterScopeColumn $scopeColumn,
        private StandingCandidates $standingCandidates,
    ) {}

    /**
     * The students of an instructor: the candidates are those registered and those not completed, and a
     * candidate who is not registered is kept only in good standing.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  ?int  $courseKey  The course; null for every course.
     */
    #[\Override]
    public function getStudents(int $instructorKey, ?int $courseKey = null): StudentSet
    {
        $registered = $this->connections->connection()->table('event_registrations')->select('event_registrations.person_id')
            ->whereNull('event_registrations.canceled_at')
            ->whereIn('event_registrations.event_id', $this->teaching->queryClassesTaughtNow($instructorKey, $courseKey));
        $listed = $this->instructors->listCourses($instructorKey);

        return $this->set($registered, $this->notCompletedCourses($courseKey === null ? $listed : array_values(array_intersect($listed, [$courseKey]))));
    }

    /**
     * Which of some people are an instructor's students.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?int  $courseKey  The course; null for every course.
     * @return list<int>
     */
    #[\Override]
    public function listStudents(int $instructorKey, array $personKeys, ?int $courseKey = null): array
    {
        if ($personKeys === []) {
            return [];
        }
        $set = $this->getStudents($instructorKey, $courseKey);
        $people = array_values(Person::query()->whereIn('id', array_values(array_unique($personKeys)))->whereIn('id', $set->candidates)->orderBy('id')->get()->all());

        return array_map(static fn (Person $person): int => $person->id, $set->kept($people));
    }

    /**
     * The people registered for a class of a course: every registration of a class of it that is not canceled.
     *
     * @param  int  $courseKey  The course.
     */
    #[\Override]
    public function queryRegistered(int $courseKey): QueryBuilder
    {
        return $this->connections->connection()->table('event_registrations')->select('event_registrations.person_id')
            ->whereNull('event_registrations.canceled_at')
            ->whereIn('event_registrations.event_id', $this->connections->connection()->table('events')->select('events.id')->where('events.course_id', $courseKey));
    }

    /**
     * The people who hold every certification a course grants, counting now.
     *
     * @param  int  $courseKey  The course.
     */
    #[\Override]
    public function queryCompleted(int $courseKey): QueryBuilder
    {
        $query = $this->connections->connection()->table('people', 'student')->select('student.id');

        return $this->grantsAny($courseKey) ? $query->whereNotExists($this->lacking([$courseKey])) : $query->whereRaw('false');
    }

    /**
     * Which of some people hold every certification a course grants, counting now.
     *
     * @param  int  $courseKey  The course.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, bool>
     */
    #[\Override]
    public function listCompleted(int $courseKey, array $personKeys): array
    {
        $done = $personKeys === [] ? [] : array_flip(array_map(intval(...), $this->queryCompleted($courseKey)->whereIn('student.id', $personKeys)->pluck('student.id')->all()));
        $answers = [];
        foreach ($personKeys as $key) {
            $answers[$key] = isset($done[$key]);
        }

        return $answers;
    }

    /**
     * A set of the people registered, with the members not completed of some courses.
     *
     * @param  QueryBuilder  $registered  The people registered (`event_registrations.person_id`).
     * @param  list<int>  $courses  The courses whose members not completed are in it, each `notCompleted` and granting a certification.
     */
    private function set(QueryBuilder $registered, array $courses): StudentSet
    {
        $candidates = $this->connections->connection()->table('people', 'student')->select('student.id')->where(function (QueryBuilder $in) use ($registered, $courses): void {
            $in->whereIn('student.id', $registered);
            if ($courses !== []) {
                $in->orWhere(fn (QueryBuilder $waiting): QueryBuilder => $waiting
                    ->whereIn('student.id', $this->standingCandidates->people(Standing::Good, $this->days->now())->select('id'))
                    ->whereExists($this->lacking($courses)));
            }
        });
        if ($courses === []) {
            return new StudentSet($candidates);
        }

        return new StudentSet($candidates, function (array $people) use ($registered): array {
            /** @var list<Person> $people */
            $keys = array_map(static fn (Person $person): int => $person->id, $people);
            $onRoster = array_flip(array_map(intval(...), (clone $registered)->whereIn('event_registrations.person_id', $keys)->distinct()->pluck('event_registrations.person_id')->all()));
            $others = array_values(array_filter($people, static fn (Person $person): bool => ! isset($onRoster[$person->id])));
            $standings = $others === [] ? [] : $this->standings->getPersonStatusesNow($others);

            // A member whose paid first term waits for a course is a member for classes (EVT-1, MEM-24).
            return array_values(array_filter($people, static fn (Person $person): bool => isset($onRoster[$person->id]) || (isset($standings[$person->id]) && ($standings[$person->id]->standing === Standing::Good || $standings[$person->id]->firstTermWaits))));
        });
    }

    /**
     * Of some courses, those not retired whose roster scope is `notCompleted` and that grant a certification
     * not deleted, in one statement; none while the migration that keeps the scope is pending.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return list<int>
     */
    private function notCompletedCourses(array $courseKeys): array
    {
        if ($courseKeys === [] || ! $this->scopeColumn->isThere()) {
            return [];
        }

        return array_values(array_map(intval(...), $this->connections->connection()->table('courses')->whereIn('courses.id', $courseKeys)
            ->where('courses.roster_scope', RosterScope::NotCompleted->value)
            // A retired course reads as `registered`, as one that grants nothing does.
            ->whereNull('courses.retired_at')
            ->whereExists(fn (QueryBuilder $granted): QueryBuilder => $granted->selectRaw('1')->from('certifications')->whereColumn('certifications.course_id', 'courses.id')->whereNull('certifications.retired_at'))
            ->pluck('courses.id')->all()));
    }

    /**
     * Whether a course grants a certification not deleted.
     *
     * @param  int  $courseKey  The course.
     */
    private function grantsAny(int $courseKey): bool
    {
        return $this->connections->connection()->table('certifications')->where('course_id', $courseKey)->whereNull('retired_at')->exists();
    }

    /**
     * A certification one of some courses grants that the person `student` does not hold counting today:
     * a condition on a query of `people` as `student`.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     */
    private function lacking(array $courseKeys): \Closure
    {
        [$condition, $bindings] = $this->certificationStandings->countingCondition($this->days->today());

        return static function (QueryBuilder $lacking) use ($courseKeys, $condition, $bindings): void {
            $lacking->selectRaw('1')->from('certifications', 'granted')->whereIn('granted.course_id', $courseKeys)->whereNull('granted.retired_at')
                ->whereNotExists(static function (QueryBuilder $held) use ($condition, $bindings): void {
                    $held->selectRaw('1')->from('certification_holdings')
                        ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
                        ->whereColumn('certification_holdings.person_id', 'student.id')
                        ->whereColumn('certification_holdings.certification_id', 'granted.id')
                        ->whereExists(static fn (QueryBuilder $grants): QueryBuilder => $grants->selectRaw('1')->from('certification_grants')->whereColumn('certification_grants.certification_holding_id', 'certification_holdings.id'))
                        ->whereRaw($condition, $bindings);
                });
        };
    }
}
