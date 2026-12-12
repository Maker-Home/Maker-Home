<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Events\CourseInstructorList;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationStandings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who is on a course's list of instructors, as the events part asks it when a class's instructors are set,
 * the permission function asks it for the relationship `courseInstructor`, and the read of who is calling
 * and the form that schedules a class ask which courses a person teaches (docs/design.md CERT-11, EVT-11):
 * a person who holds the certification the course names for its teachers, current or due for renewal, read
 * from their holdings each time (CERT-6, P6). Of them, those with a row in `course_active_instructors`
 * are active, and are the ones told that the course needs a teacher; how many are active is the one rule
 * a course needs more instructors by (EVT-41). The list of courses is narrowed to those a person is on the
 * list of, and a course's answer reads whether the caller is on its list and active. It asks nothing
 * of a caller, so the permission function, which asks the events part who teaches, is not among what it
 * needs.
 */
final readonly class CourseInstructorCheck implements CourseInstructorList
{
    /** How a moment is written to compare with a course's, to the microsecond and with its zone. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  CertificationHoldings  $holdings  Which certifications a person holds that count, and today.
     * @param  CertificationStandings  $standings  The rule of a holding that counts, as a condition of a query.
     * @param  ConnectionResolverInterface  $connections  The courses a person teaches, read in one statement. Its default connection is asked at each call.
     * @param  CourseActiveInstructorsTable  $table  Whether who is active for each course is kept yet.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationStandings $standings,
        private ConnectionResolverInterface $connections,
        private CourseActiveInstructorsTable $table,
    ) {}

    /**
     * Which of some people are on a course's list.
     *
     * @param  int  $courseKey  The course's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    #[\Override]
    public function listInstructors(int $courseKey, array $personKeys): array
    {
        $certificationKey = Course::query()->whereKey($courseKey)->value('instructor_certification_id');
        if ($certificationKey === null || $personKeys === []) {
            return [];
        }
        $on = [];
        foreach (Person::query()->whereKey(array_values(array_unique($personKeys)))->orderBy('id')->get()->all() as $person) {
            if ($this->holdings->countingOf($person, [(int) $certificationKey]) !== []) {
                $on[] = $person->id;
            }
        }

        return $on;
    }

    /**
     * Of some certifications, those a course names as its instructor certification, retired courses
     * included (CERT-11), in one statement.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return list<int> Their row keys, in ascending order.
     */
    public function instructorCertificationKeys(array $certificationKeys): array
    {
        if ($certificationKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), Course::query()->whereIn('instructor_certification_id', array_values(array_unique($certificationKeys)))
            ->distinct()->orderBy('instructor_certification_id')->pluck('instructor_certification_id')->all()));
    }

    /**
     * The people on a course's list who are active for it. While the migration that adds who is active is
     * pending, everyone on the list.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<int>
     */
    #[\Override]
    public function listActiveInstructors(int $courseKey): array
    {
        $query = $this->active($this->connections->connection()->table('courses')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('courses.id', $courseKey));

        return array_values(array_unique(array_map(intval(...), $query->orderBy('certification_holdings.id')->pluck('certification_holdings.person_id')->all())));
    }

    /**
     * How many people are active for the course of the row of `courses`, by the rule
     * {@see listActiveInstructors()} asks of one course, as a query that counts them, for a query of courses
     * to read beside each course or to filter by (EVT-41).
     */
    public function activeCount(): QueryBuilder
    {
        return $this->active($this->connections->connection()->table('certification_holdings')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certification_holdings.certification_id', 'courses.instructor_certification_id'))
            ->selectRaw('count(DISTINCT certification_holdings.person_id)');
    }

    /**
     * The courses, retired ones included, on whose list of instructors a person is today, by the rule
     * {@see listCourses()} asks, each with whether they are active for it, found in one statement. While the
     * migration that adds who is active is pending, active for each.
     *
     * @param  int  $personKey  The person's row key.
     * @return array<int, bool> Whether they are active, by the courses' row keys.
     */
    public function listedOnWithActive(int $personKey): array
    {
        $query = $this->listing($personKey)->select('courses.id');
        if ($this->table->isThere()) {
            $query->selectRaw('EXISTS (SELECT 1 FROM course_active_instructors WHERE course_active_instructors.course_id = courses.id AND course_active_instructors.person_id = ?) AS active', [$personKey]);
        } else {
            $query->selectRaw('true AS active');
        }
        $listed = [];
        foreach ($query->distinct()->get()->all() as $row) {
            $listed[(int) $row->id] = (bool) $row->active;
        }

        return $listed;
    }

    /**
     * The courses a person may schedule a class of.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    #[\Override]
    public function listSchedulableCourses(int $personKey): array
    {
        return array_values(array_map(intval(...), $this->taught($personKey)->orderBy('courses.name')->orderBy('courses.id')->pluck('courses.id')->all()));
    }

    /**
     * The courses on whose list the person is, retired ones included.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    #[\Override]
    public function listCourses(int $personKey): array
    {
        return array_values(array_unique(array_map(intval(...), $this->listing($personKey)->pluck('courses.id')->all())));
    }

    /**
     * Narrow a query of courses to those on whose list of instructors a person is today, by the rule
     * {@see listCourses()} asks, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Course>  $courses  The query.
     * @param  int  $personKey  The person's row key.
     */
    public function narrowToListedOn(Builder $courses, int $personKey): void
    {
        $courses->whereIn('courses.id', $this->listing($personKey)->select('courses.id'));
    }

    /**
     * Whether the person may schedule a class of any course.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function hasSchedulableCourse(int $personKey): bool
    {
        return $this->taught($personKey)->exists();
    }

    /**
     * Everyone on the list of instructors of any course not retired, by the rule {@see listInstructors()}
     * asks of one course, written as one query of the people's row keys, for a query of people to keep to.
     */
    public function onAnyListNow(): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->standings->countingCondition($today);

        return $this->connections->connection()->table('courses')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereNull('courses.retired_at')
            ->whereRaw($counting, $countingBindings)
            ->select('certification_holdings.person_id');
    }

    /**
     * Whether a person was on the list of instructors of a course not retired at a moment: a holding of its
     * certification for teachers that counted then, as the certifications part says a holding counted at a
     * moment, of a course not retired by then.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function onAnyListAt(Person $person, \DateTimeImmutable $at): bool
    {
        $certificationKeys = array_values(array_unique(array_map(intval(...), Course::query()->whereNotNull('instructor_certification_id')
            ->where(static function (Builder $courses) use ($at): void {
                $courses->whereNull('retired_at')->orWhere('retired_at', '>', CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT));
            })->pluck('instructor_certification_id')->all())));

        return $this->holdings->countingAt($this->holdings->recordsOf([$person->id], $certificationKeys)[$person->id] ?? [], $at) !== [];
    }

    /**
     * The courses not retired whose certification for teachers the person holds today in a state that
     * counts, current or due for renewal, by the rule {@see listInstructors()} asks of one course
     * (CERT-6), written as one query.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function taught(int $personKey): QueryBuilder
    {
        return $this->listing($personKey)->whereNull('courses.retired_at');
    }

    /**
     * The courses, retired ones included, whose certification for teachers the person holds today in a
     * state that counts, by the rule {@see listInstructors()} asks of one course, written as one query.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function listing(int $personKey): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->standings->countingCondition($today);

        return $this->connections->connection()->table('courses')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $personKey)
            ->whereRaw($counting, $countingBindings);
    }

    /**
     * Keep, of a query that reads `certification_holdings` joined to `certifications` and refers to a row
     * of `courses`, the holdings of people active for that course: a holding current or due for renewal
     * today, of a person with a row for the course in `course_active_instructors`. While the migration that
     * adds that table is pending, every such holding (CERT-11).
     *
     * @param  QueryBuilder  $holdings  The query.
     */
    private function active(QueryBuilder $holdings): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->standings->countingCondition($today);
        $holdings->whereRaw($counting, $countingBindings);
        if ($this->table->isThere()) {
            $holdings->whereExists(static fn (QueryBuilder $row): QueryBuilder => $row->from('course_active_instructors')
                ->whereColumn('course_active_instructors.course_id', 'courses.id')
                ->whereColumn('course_active_instructors.person_id', 'certification_holdings.person_id'));
        }

        return $holdings;
    }
}
