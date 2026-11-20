<?php

declare(strict_types=1);

namespace App\Contracts\Courses;

use App\Support\Courses\StudentSet;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whom a course's instructors see, as the courses part answers it (docs/design.md EVT-1, PRM-15): the one
 * place that says who a student is. A person is a student of an instructor through a course when they are
 * registered for a class of it that the instructor teaches now, as the class's roster gives them; or when
 * the course's roster scope is `notCompleted`, the instructor is on its list of instructors, and the person
 * is a member in good standing who does not hold, counting now, every certification the course grants. A
 * course that grants none reads as `registered`. Worked out at each call and stored nowhere (P6); whether
 * the relationship `student` counts for a caller is the permission function's, which asks this.
 */
interface CourseStudents
{
    /**
     * The students of an instructor, through one course or through any, for a list to keep to.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  ?int  $courseKey  The course; null for every course.
     */
    public function studentsOf(int $instructorKey, ?int $courseKey = null): StudentSet;

    /**
     * Which of some people are students of an instructor, through one course or through any, in a fixed
     * number of statements however many are asked about.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?int  $courseKey  The course; null for every course.
     * @return list<int> The row keys of those who are, each once.
     */
    public function studentsAmong(int $instructorKey, array $personKeys, ?int $courseKey = null): array;

    /**
     * The people a course's instructors would see, taken together: everyone registered for a class of
     * it, and for a course whose roster scope is `notCompleted` every member in good standing who has not
     * completed it. A list for a caller who lists every person keeps to it.
     *
     * @param  int  $courseKey  The course.
     */
    public function seenByInstructorsOf(int $courseKey): StudentSet;

    /**
     * The people who have completed a course, for a query of people to keep to: those who hold, counting
     * now, every certification it grants not deleted. Completing is holding what it grants, so nobody has
     * completed a course that grants none.
     *
     * @param  int  $courseKey  The course.
     * @return QueryBuilder The people's row keys (`people.id`).
     */
    public function completed(int $courseKey): QueryBuilder;

    /**
     * Which of some people have completed a course, as {@see self::completed()} says, in at most two
     * statements for them all.
     *
     * @param  int  $courseKey  The course.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, bool> By the person's row key.
     */
    public function completedAmong(int $courseKey, array $personKeys): array;

    /**
     * The courses through which a person is a student of an instructor now: those of the classes the
     * instructor teaches that the person is registered for, and those on whose list the instructor is that
     * show them the person as not completed.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  int  $personKey  The person's row key.
     * @return list<int> The courses' row keys, each once, in order.
     */
    public function coursesThrough(int $instructorKey, int $personKey): array;
}
