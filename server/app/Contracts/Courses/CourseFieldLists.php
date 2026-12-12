<?php

declare(strict_types=1);

namespace App\Contracts\Courses;

use App\Support\Courses\EditableFieldItem;

/**
 * The fields each course lets its instructors set for its students, as the courses part keeps them
 * (docs/design.md EVT-1, MEM-13): read only from the course, and none while the list's migration is
 * pending.
 */
interface CourseFieldLists
{
    /**
     * Each course's list, in its order.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<EditableFieldItem>> By the course's row key; a course that lists none is left out.
     */
    public function getListsByCourse(array $courseKeys): array;
}
