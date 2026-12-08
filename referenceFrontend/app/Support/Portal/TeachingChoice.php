<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\TeachingOffer;
use App\Support\Events\MeetingChoice;

/**
 * One line of the dropdown of "Interested in teaching a course" (docs/design.md EVT-18, EVT-41, POR-12),
 * and what choosing it makes. The dropdown has two groups.
 *
 * - **Needs a teacher:** each course that needs more instructors (`needsMoreInstructors`, EVT-41's rule,
 *   the courses the card "Courses that need teachers" lists to everyone), by name, then each coming class
 *   with no instructor, by its first meeting, named with its day. A course or class of a course the person is certified to teach, being on its
 *   list of instructors, makes an offer to teach ({@see self::OFFER_COURSE}, {@see self::OFFER_CLASS});
 *   any other makes an instructor application for its course ({@see self::APPLY}).
 * - **All courses:** every other course the person may be offered, by name: no course they are on the
 *   list of instructors of, and none whose application stands in the first group.
 *
 * A course applied for reads "(applied)" and one offered for "(offered)", and each is drawn disabled, as is
 * a course the server's `yours` says the person may not apply for now. A line's value names what it makes
 * and its record: `apply-{courseId}`, with `-{eventId}` for a class, `offerCourse-{courseId}` or
 * `offerClass-{eventId}`.
 */
final readonly class TeachingChoice
{
    /** The dropdown's first group. */
    public const string NEEDS_TEACHER = 'Needs a teacher';

    /** The dropdown's second group. */
    public const string ALL_COURSES = 'All courses';

    /** What makes an instructor application for a course. */
    public const string APPLY = 'apply';

    /** What makes an offer to teach a course, with the dates the person can. */
    public const string OFFER_COURSE = 'offerCourse';

    /** What makes an offer to teach a class. */
    public const string OFFER_CLASS = 'offerClass';

    /** What follows the name of a course the person applied for. */
    public const string APPLIED = ' (applied)';

    /** What follows the name of a course or class the person offered to teach. */
    public const string OFFERED = ' (offered)';

    /** What the form says where nothing can be chosen. */
    public const string NONE = "You can't apply to teach any course now.";

    /**
     * @param  string  $value  What the dropdown sends.
     * @param  string  $label  What the dropdown shows.
     * @param  bool  $needsTeacher  Whether it stands in the first group.
     * @param  string  $makes  What choosing it makes: {@see self::APPLY}, {@see self::OFFER_COURSE} or {@see self::OFFER_CLASS}.
     * @param  string  $courseId  Its course's id.
     * @param  bool  $disabled  Whether it cannot be chosen.
     */
    public function __construct(
        public string $value,
        public string $label,
        public bool $needsTeacher,
        public string $makes,
        public string $courseId,
        public bool $disabled,
    ) {}

    /**
     * The lines to choose from, the first group first.
     *
     * @param  list<Course>  $courses  The courses, as listCourses answers them to the person.
     * @param  list<CalendarEvent>  $classes  The coming classes with no instructor, as listEvents answers them.
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a class's day is named.
     * @return list<self>
     */
    public static function choices(array $courses, array $classes, array $offers, \DateTimeZone $zone): array
    {
        $byId = [];
        foreach ($courses as $course) {
            $byId[$course->id] = $course;
        }
        $first = [];
        $named = $courses;
        usort($named, static fn (Course $one, Course $other): int => mb_strtolower($one->name) <=> mb_strtolower($other->name));
        foreach ($named as $course) {
            if ($course->needsMoreInstructors === true) {
                $first[] = self::instructorOf($course)
                    ? self::offer(self::OFFER_COURSE, $course->id, $course->id, $course->name, self::offered($offers, static fn (TeachingOffer $one): bool => $one->event === null && $one->course->id === $course->id))
                    : self::apply($course, $course->name, '', true);
            }
        }
        $coming = [];
        foreach ($classes as $class) {
            $meeting = MeetingChoice::ordered($class->meetings)[0] ?? null;
            $course = $class->course !== null ? ($byId[$class->course->id] ?? null) : null;
            if ($meeting !== null && $course !== null) {
                $coming[] = [$meeting->startsAt->getTimestamp(), $class, $course, $class->title.', '.$meeting->startsAt->setTimezone($zone)->format(CourseCard::DAY)];
            }
        }
        usort($coming, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        foreach ($coming as [, $class, $course, $label]) {
            $first[] = self::instructorOf($course)
                ? self::offer(self::OFFER_CLASS, $class->id, $course->id, $label, self::offered($offers, static fn (TeachingOffer $one): bool => $one->event?->id === $class->id))
                : self::apply($course, $label, '-'.$class->id, true);
        }
        $applied = array_map(static fn (self $choice): string => $choice->courseId, array_filter($first, static fn (self $choice): bool => $choice->makes === self::APPLY));
        $rest = [];
        foreach ($named as $course) {
            if (! self::instructorOf($course) && ! in_array($course->id, $applied, true)) {
                $rest[] = self::apply($course, $course->name, '', false);
            }
        }

        return [...$first, ...$rest];
    }

    /**
     * What a value sent names: what it makes and the id of its course or class; null for a value no line
     * sends.
     *
     * @param  string  $value  The value sent.
     * @return ?array{makes: string, id: string}
     */
    public static function read(string $value): ?array
    {
        if (preg_match('/^('.self::APPLY.'|'.self::OFFER_COURSE.'|'.self::OFFER_CLASS.')-([A-Za-z0-9]{22})(?:-[A-Za-z0-9]{22})?$/', $value, $found) !== 1) {
            return null;
        }
        if ($found[1] !== self::APPLY && strlen($value) !== strlen($found[1]) + 23) {
            return null;
        }

        return ['makes' => $found[1], 'id' => $found[2]];
    }

    /**
     * Whether the person is on the course's list of instructors, so certified to teach it (CERT-11).
     *
     * @param  Course  $course  The course.
     */
    private static function instructorOf(Course $course): bool
    {
        return $course->yours?->instructor !== null;
    }

    /**
     * A line that makes an instructor application for a course.
     *
     * @param  Course  $course  The course.
     * @param  string  $label  The course's name, or the class's title with its day.
     * @param  string  $class  `-{eventId}` for a class; empty for the course.
     * @param  bool  $needsTeacher  Whether it stands in the first group.
     */
    private static function apply(Course $course, string $label, string $class, bool $needsTeacher): self
    {
        $applied = $course->yours?->instructorApplication !== null;

        return new self(self::APPLY.'-'.$course->id.$class, $label.($applied ? self::APPLIED : ''), $needsTeacher, self::APPLY, $course->id, $applied || ! ($course->yours->mayApply ?? false));
    }

    /**
     * A line that makes an offer to teach.
     *
     * @param  string  $makes  {@see self::OFFER_COURSE} or {@see self::OFFER_CLASS}.
     * @param  string  $id  The course's or the class's id.
     * @param  string  $courseId  Its course's id.
     * @param  string  $label  The course's name, or the class's title with its day.
     * @param  bool  $offered  Whether the person's offer for it is open.
     */
    private static function offer(string $makes, string $id, string $courseId, string $label, bool $offered): self
    {
        return new self($makes.'-'.$id, $label.($offered ? self::OFFERED : ''), true, $makes, $courseId, $offered);
    }

    /**
     * Whether one of the person's open offers is for a line.
     *
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @param  \Closure(TeachingOffer): bool  $isFor  Whether an offer is for the line.
     */
    private static function offered(array $offers, \Closure $isFor): bool
    {
        foreach ($offers as $offer) {
            if ($isFor($offer)) {
                return true;
            }
        }

        return false;
    }
}
