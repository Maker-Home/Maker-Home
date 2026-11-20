<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\People\Person;
use App\Services\Audit\RequestReach;
use App\Support\Api\Caller;
use App\Support\Courses\StudentSet;
use App\Support\Refusal;

/**
 * Whom a caller reaches through the relationship `student` (docs/design.md EVT-1, PRM-15), as the
 * permission function answers it: it holds as `instructor` holds, only while the caller's roles' powers
 * are live, a personal token's among them, and never for a key or a token issued for one record; and who a
 * student is, the courses part says. A list of people and what a person's answer gives beyond their name
 * ask it here.
 */
interface StudentReach
{
    /**
     * The caller's students, through one course or any, for a list of people to keep to: null where the
     * caller's credential reaches nobody through `student`, and a refusal that the second factor is
     * needed where only the roles' powers are missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?int  $courseKey  The course; null for every course.
     */
    public function studentsOf(Caller $caller, ?int $courseKey = null): StudentSet|Refusal|null;

    /**
     * Which of some people the caller reaches through `student` now, in a fixed number of statements.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return list<int> The row keys of those reached, each once.
     */
    public function studentsAmong(Caller $caller, array $people): array;

    /**
     * Note, for the request's audit entries ({@see RequestReach}), the courses through
     * which a person is the caller's student now, so a recorded reading of them names those courses;
     * nothing where the caller reaches them through no course.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     */
    public function noteCoursesThrough(Caller $caller, Person $person): void;
}
