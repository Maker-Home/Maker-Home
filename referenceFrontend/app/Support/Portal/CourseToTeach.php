<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Course;

/**
 * One course in the dropdown of "Interested in teaching a course" (docs/design.md EVT-41, POR-12), from a
 * course as listCourses answers it to the person. A course the person is on the list of instructors of is
 * not offered. One they applied for reads "(applied)" after its name, and it and any other the server's
 * `yours` says they may not apply for now are drawn disabled.
 */
final readonly class CourseToTeach
{
    /** What follows the name of a course the person applied for. */
    public const string APPLIED = ' (applied)';

    /** What the form says where no course can be chosen. */
    public const string NONE = "You can't apply to teach any course now.";

    /**
     * @param  string  $id  The course's id.
     * @param  string  $label  What the dropdown shows: its name, with "(applied)" where the person applied for it.
     * @param  bool  $needsTeachers  Whether it needs more instructors.
     * @param  bool  $disabled  Whether it cannot be chosen.
     */
    public function __construct(
        public string $id,
        public string $label,
        public bool $needsTeachers,
        public bool $disabled,
    ) {}

    /**
     * The courses to choose from: those that need teachers first, by name, then every other, by name.
     *
     * @param  list<Course>  $courses  The courses, as listCourses answers them.
     * @return list<self>
     */
    public static function choices(array $courses): array
    {
        $choices = [];
        foreach ($courses as $course) {
            if ($course->yours?->instructor !== null) {
                continue;
            }
            $applied = $course->yours?->instructorApplication !== null;
            $choices[] = new self(
                $course->id,
                $course->name.($applied ? self::APPLIED : ''),
                $course->needsMoreInstructors ?? false,
                $applied || ! ($course->yours->mayApply ?? false),
            );
        }
        usort($choices, static fn (self $a, self $b): int => [! $a->needsTeachers, mb_strtolower($a->label)] <=> [! $b->needsTeachers, mb_strtolower($b->label)]);

        return $choices;
    }
}
