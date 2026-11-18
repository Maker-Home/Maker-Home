<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\EventGround\EventCategoryBook;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\Course as CourseAnswer;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Courses\WhoCanComeLine;
use App\Http\Resources\Memberships\Money;
use App\Models\Courses\Course;
use App\Services\EventGround\AgeLineCheck;
use App\Services\EventGround\EventAccessPlaces;
use App\Support\Api\Caller;
use App\Support\EventGround\EventAccess;
use App\Support\Memberships\Money as MoneyValue;

/**
 * The answers of the courses operations: a course with its categories, and who can come with a line for
 * every age band as the bands are set now, a band with no line of its own reading alone, what its
 * classes' registrations open, and its certifications that the caller may see. A page is read together,
 * one query for its lines, one for its categories, four for the places its classes open, two for its
 * certifications and one for those its teachers hold.
 */
final readonly class CourseAnswers
{
    /**
     * @param  Courses  $courses  The lines set on each course.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  EventCategoryBook  $categories  The categories' names.
     * @param  EventAccessPlaces  $places  What each course's classes' registrations open, each place by its summary.
     * @param  CourseCertifications  $certifications  What each grants, refreshes and requires.
     * @param  CourseInstructors  $instructors  The certification each names for its teachers.
     */
    public function __construct(
        private Courses $courses,
        private AgeLineCheck $ageLines,
        private EventCategoryBook $categories,
        private EventAccessPlaces $places,
        private CourseCertifications $certifications,
        private CourseInstructors $instructors,
    ) {}

    /**
     * The answers for courses, in the order given.
     *
     * @param  list<Course>  $courses  The courses.
     * @param  Caller  $caller  Who is calling, who is given the certifications they may see.
     * @return list<CourseAnswer>
     */
    public function courses(array $courses, Caller $caller): array
    {
        $certifications = $this->certifications->listsOf($courses, $caller);
        $teachers = $this->instructors->certificationsOf($courses);
        $lines = $this->courses->linesOf($courses);
        $categoryKeys = $this->courses->categoryKeysOf($courses);
        $categories = $this->categories->byKeys(array_values(array_unique(array_merge([], ...array_values($categoryKeys)))));
        $stored = $this->courses->accessOf($courses);
        $access = $this->places->answers(array_map(static fn (Course $course): EventAccess => $stored[$course->id], $courses));
        $answers = [];
        foreach ($courses as $index => $course) {
            $everyBand = [];
            foreach ($this->ageLines->forEveryBand($lines[$course->id]) as $bandLine) {
                $everyBand[] = WhoCanComeLine::of($bandLine['band'], $bandLine['line']);
            }
            $named = [];
            foreach ($categoryKeys[$course->id] ?? [] as $key) {
                if (isset($categories[$key])) {
                    $named[] = new CalendarNamed($categories[$key]->id, $categories[$key]->name);
                }
            }
            $answers[] = new CourseAnswer(
                $course->publicId(),
                $course->name,
                $course->description,
                self::money($course->memberPrice()),
                self::money($course->nonmemberPrice()),
                self::money($course->materialsFee()),
                $course->length_seconds,
                $course->seats,
                $access[$index],
                $named,
                new WhoCanCome($course->audience, $everyBand),
                $course->waiver_asked,
                array_map(CertificationSummary::of(...), $certifications[$course->id]['granted']),
                array_map(CertificationSummary::of(...), $certifications[$course->id]['refreshed']),
                array_map(CertificationSummary::of(...), $certifications[$course->id]['required']),
                isset($teachers[$course->id]) ? CertificationSummary::of($teachers[$course->id]) : null,
                $course->retired_at,
                $course->created_at,
                $course->updated_at,
            );
        }

        return $answers;
    }

    /**
     * The answer for one course.
     *
     * @param  Course  $course  The course.
     * @param  Caller  $caller  Who is calling.
     */
    public function course(Course $course, Caller $caller): CourseAnswer
    {
        return $this->courses([$course], $caller)[0];
    }

    /**
     * An amount as the API gives it, or null for none.
     *
     * @param  ?MoneyValue  $money  The amount.
     */
    private static function money(?MoneyValue $money): ?Money
    {
        return $money === null ? null : Money::of($money);
    }
}
