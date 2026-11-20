<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Support\EventGround\CourseFacts;

/**
 * How another part reads a course, the reusable definition of a class (docs/design.md EVT-1): by its
 * public id, or by the row keys an event holds. Both answer a retired course too, since an event that
 * names one keeps it.
 */
interface CourseBook
{
    /**
     * The course a public id names, retired or not.
     *
     * @param  string  $courseId  The course's public id.
     * @return ?CourseFacts The course, with `retired` true where it is retired, or null where the id names no course.
     */
    public function find(string $courseId): ?CourseFacts;

    /**
     * The courses that row keys name, retired ones included. A key that names no course is not among them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CourseFacts> Each course by its row key.
     */
    public function byKeys(array $keys): array;

    /**
     * The name of every course in use, not retired, found in one statement.
     *
     * @return array<string, string> Each name by the course's public id.
     */
    public function namesInUse(): array;
}
