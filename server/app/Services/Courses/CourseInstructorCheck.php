<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\EventGround\CourseInstructorList;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;

/**
 * Who is on a course's list of instructors, as the events part asks it when a class's instructors are set
 * (docs/design.md CERT-11, EVT-11): a person who holds the certification the course names for its
 * teachers, current or due for renewal, read from their holdings each time (CERT-6, P6). It asks nothing
 * of a caller, so the permission function, which asks the events part who teaches, is not among what it
 * needs.
 */
final readonly class CourseInstructorCheck implements CourseInstructorList
{
    /**
     * @param  CertificationHoldings  $holdings  Which certifications a person holds that count.
     */
    public function __construct(private CertificationHoldings $holdings) {}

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
}
