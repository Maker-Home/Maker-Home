<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ChangeCourseRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Services\EventGround\EventAccessPlaces;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what is sent changes, a value sent as
 * null is taken away, and the lines, where sent, replace the course's whole. Each change of a line is in
 * the audit trail like any other. Its prices, materials fee, length and seats hold for every class of it at
 * once, as its rules do; what a person paid, and a purchase already open, keep their own. What a class's
 * registrations open, where sent, replaces the course's whole, each area and tool one the caller may see
 * (EVT-34), and changes no class already made.
 */
final readonly class ChangeCourse
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer.
     * @param  EventAccessPlaces  $places  The places a class's registrations open, each found and reached.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
        private EventAccessPlaces $places,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCourseRequest  $request  What changes.
     * @param  CourseRecord  $courseId  The course the path names.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                        organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                        starts no band; `unknownReference` naming the field of a category, an area
     *                        or a tool not on record, retired, or an area or a tool the caller may not see;
     *                        `eventIncomplete` naming a price cleared that a published class of it needs.
     */
    public function __invoke(ChangeCourseRequest $request, CourseRecord $courseId): Course|Refusal
    {
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve(Caller::of($request), $sent, EventAccessFields::FIELD.'.');
        if ($access instanceof Refusal) {
            return $access;
        }
        $course = $this->courses->change($courseId, $request->change(), $access);

        return $course instanceof Refusal ? $course : $this->answers->course($course);
    }
}
