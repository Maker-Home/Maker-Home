<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Requests\PayArrangements\SetCoursePayArrangementRequest;
use App\Http\Resources\InstructorPay\PayArrangement;
use App\Models\Courses\Course;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Set how the instructors of every class of a course are paid (docs/design.md INS-3): the events role or
 * the treasurer sends the type and what it needs, whole, in place of what the course had. Every class of it
 * that states no arrangement of its own follows it from then on. The audit trail keeps what stood before.
 */
final readonly class SetCoursePayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Sets it.
     * @param  PayArrangementReader  $reader  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Set it.
     *
     * @param  SetCoursePayArrangementRequest  $request  The arrangement.
     * @param  Course|CourseForAudience  $courseId  The course the path names, as its path resolves it.
     * @return PayArrangement|Refusal A refusal: `currencyRefused` for an amount in another currency than the organization's.
     */
    public function __invoke(SetCoursePayArrangementRequest $request, Course|CourseForAudience $courseId): PayArrangement|Refusal
    {
        $course = CourseForAudience::courseOf($courseId);
        $set = $this->arrangements->setForCourse($course, $request->terms());
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->reader->ofCourses([$course])[$course->id];
    }
}
