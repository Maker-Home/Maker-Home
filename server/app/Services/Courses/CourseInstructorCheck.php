<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\EventGround\CourseInstructorList;
use App\Enums\Certifications\CertificationState;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationStandings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * Who is on a course's list of instructors, as the events part asks it when a class's instructors are set,
 * the permission function asks it for the relationship `courseInstructor`, and the read of who is calling
 * and the form that schedules a class ask which courses a person teaches (docs/design.md CERT-11, EVT-11):
 * a person who holds the certification the course names for its teachers, current or due for renewal, read
 * from their holdings each time (CERT-6, P6). Of them, those with a row in `course_active_instructors`
 * are active, and are the ones told that the course needs a teacher. It asks nothing
 * of a caller, so the permission function, which asks the events part who teaches, is not among what it
 * needs.
 */
final readonly class CourseInstructorCheck implements CourseInstructorList
{
    /**
     * @param  CertificationHoldings  $holdings  Which certifications a person holds that count, and today.
     * @param  CertificationStandings  $standings  The rule of a holding that counts, as a condition of a query.
     * @param  ConnectionInterface  $database  The courses a person teaches, read in one statement.
     * @param  CourseActiveInstructorsTable  $table  Whether who is active for each course is kept yet.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationStandings $standings,
        private ConnectionInterface $database,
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
    public function instructorsAmong(int $courseKey, array $personKeys): array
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
     * The people on a course's list who are active for it. While the migration that adds who is active is
     * pending, everyone on the list.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<int>
     */
    #[\Override]
    public function activeInstructorsOf(int $courseKey): array
    {
        $today = $this->holdings->today();
        [$current, $currentBindings] = $this->standings->condition(CertificationState::Current, $today);
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $today);
        $query = $this->database->table('courses')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('courses.id', $courseKey)
            ->whereRaw("({$current} OR {$due})", [...$currentBindings, ...$dueBindings]);
        if ($this->table->isThere()) {
            $query->join('course_active_instructors', static function (JoinClause $join): void {
                $join->on('course_active_instructors.course_id', '=', 'courses.id')->on('course_active_instructors.person_id', '=', 'certification_holdings.person_id');
            });
        }

        return array_values(array_unique(array_map(intval(...), $query->orderBy('certification_holdings.id')->pluck('certification_holdings.person_id')->all())));
    }

    /**
     * The courses a person may schedule a class of.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    #[\Override]
    public function taughtBy(int $personKey): array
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
    public function listedOn(int $personKey): array
    {
        return array_values(array_unique(array_map(intval(...), $this->listing($personKey)->pluck('courses.id')->all())));
    }

    /**
     * Whether the person may schedule a class of any course.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function teachesAny(int $personKey): bool
    {
        return $this->taught($personKey)->exists();
    }

    /**
     * The courses not retired whose certification for teachers the person holds today in a state that
     * counts, current or due for renewal, by the rule {@see instructorsAmong()} asks of one course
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
     * state that counts, by the rule {@see instructorsAmong()} asks of one course, written as one query.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function listing(int $personKey): QueryBuilder
    {
        $today = $this->holdings->today();
        [$current, $currentBindings] = $this->standings->condition(CertificationState::Current, $today);
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $today);

        return $this->database->table('courses')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $personKey)
            ->whereRaw("({$current} OR {$due})", [...$currentBindings, ...$dueBindings]);
    }
}
