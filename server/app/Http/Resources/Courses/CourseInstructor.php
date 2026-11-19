<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;

/**
 * A person on a course's list of instructors, as the API gives it (docs/design.md CERT-11): who they are,
 * and whether they are active for the course, which every caller who reads the row is given. An active
 * instructor is told when the course or a class of it needs a teacher; one who is not still schedules a
 * class of it and offers to teach.
 */
final readonly class CourseInstructor
{
    /**
     * @param  PersonSummary  $person  The instructor.
     * @param  bool  $active  Whether they are active for the course.
     */
    public function __construct(
        public PersonSummary $person,
        public bool $active,
    ) {}

    /**
     * The row of a person.
     *
     * @param  Person  $person  The person, on the list.
     * @param  bool  $active  Whether they are active for the course.
     */
    public static function of(Person $person, bool $active): self
    {
        return new self(PersonSummary::of($person), $active);
    }
}
