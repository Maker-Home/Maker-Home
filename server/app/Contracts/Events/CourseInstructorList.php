<?php

declare(strict_types=1);

namespace App\Contracts\Events;

/**
 * Who may teach a course, as the courses part answers it to the events part (docs/design.md CERT-11,
 * EVT-11): the people who hold the certification the course names for its teachers, current or due for
 * renewal, worked out each time and stored nowhere (P6). A class's instructors are chosen from them. Of
 * them, those active for the course are the ones told that it needs a teacher.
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
    public function listInstructors(int $courseKey, array $personKeys): array;

    /**
     * The people on a course's list of instructors today, by the rule {@see self::listInstructors()} asks
     * of some people, who are active for it (CERT-11), found in one statement: those told that the course
     * or a class of it needs a teacher (EVT-18). A course that names no certification for its teachers has
     * nobody on it.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<int> The people's row keys, each once, in the order they were added to the list.
     */
    public function listActiveInstructors(int $courseKey): array;

    /**
     * The courses a person is on the list of instructors of and may schedule a class of (EVT-11): those
     * not retired, by name then by when they were made, found in one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int> The courses' row keys.
     */
    public function listSchedulableCourses(int $personKey): array;

    /**
     * The courses, retired ones included, on whose list of instructors a person is today, by the rule
     * {@see self::listInstructors()} asks of one course, found in one statement: the permission function
     * reads it once for a caller, so a page of courses costs the same however many of them they teach.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int> The courses' row keys, each once.
     */
    public function listCourses(int $personKey): array;

    /**
     * Whether {@see self::listSchedulableCourses()} would name any course, asked in one statement: the read of who is
     * calling asks it, so the member's menu offers Teaching to a person who teaches no class yet.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function hasSchedulableCourse(int $personKey): bool;
}
