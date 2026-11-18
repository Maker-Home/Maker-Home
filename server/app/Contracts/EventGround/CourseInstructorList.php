<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

/**
 * Who may teach a course, as the courses part answers it to the events part (docs/design.md CERT-11,
 * EVT-11): the people who hold the certification the course names for its teachers, current or due for
 * renewal, worked out each time and stored nowhere (P6). A class's instructors are chosen from them.
 */
interface CourseInstructorList
{
    /**
     * Which of some people are on a course's list of instructors today. A course that names no
     * certification for its teachers has nobody on it.
     *
     * @param  int  $courseKey  The course's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those on it, each once.
     */
    public function instructorsAmong(int $courseKey, array $personKeys): array;
}
