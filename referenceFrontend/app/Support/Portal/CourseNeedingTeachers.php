<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Course;

/**
 * One card of "Courses that need teachers" on the page of classes (docs/design.md EVT-41, POR-12), from a
 * course as listCourses answers it to the person: its first category as the mark, or "Class"; its name;
 * the start of its description; and what the server's `yours` makes it to the person. A person applies
 * for any course from the page's one button, Interested in teaching a course, never from a card.
 *
 * - **An open application:** the mark "Waiting for an answer".
 * - **On its list of instructors and active:** no card ({@see self::of()} gives null).
 * - **On its list and paused:** Resume my teaching, the press of "Courses you teach".
 */
final readonly class CourseNeedingTeachers
{
    /** The mark of a course the person applied for. */
    public const string WAITING = 'Waiting for an answer';

    /** The most characters of the description's first line shown. */
    public const int START = 160;

    /**
     * @param  string  $mark  Its first category, or "Class".
     * @param  string  $name  Its name.
     * @param  string  $start  The start of its description; empty where it has none.
     * @param  bool  $waiting  Whether the person's application for it is open.
     * @param  ?string  $markActive  The address Resume my teaching sends to; null where it is not offered.
     */
    public function __construct(
        public string $mark,
        public string $name,
        public string $start,
        public bool $waiting,
        public ?string $markActive,
    ) {}

    /**
     * The card for one course; null where the person teaches it actively, so it is left out.
     *
     * @param  Course  $course  The course, as listCourses answers it.
     * @param  string  $markActive  The address Resume my teaching sends to for it.
     */
    public static function of(Course $course, string $markActive): ?self
    {
        $yours = $course->yours;
        $waiting = $yours?->instructorApplication !== null;
        $instructor = $yours?->instructor;
        if (! $waiting && $instructor !== null && $instructor->active) {
            return null;
        }

        return new self(
            $course->categories[0]->name ?? CourseCard::CLASS_MARK,
            $course->name,
            self::start($course->descriptionText ?? ''),
            $waiting,
            ! $waiting && $instructor !== null ? $markActive : null,
        );
    }

    /**
     * The first line of a description, cut short where it is long.
     *
     * @param  string  $description  The description as plain text, the API's `descriptionText`.
     */
    private static function start(string $description): string
    {
        $first = trim(explode("\n", str_replace(["\r\n", "\r"], "\n", trim($description)))[0]);

        return mb_strimwidth($first, 0, self::START, '…');
    }
}
