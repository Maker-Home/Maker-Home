<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\CreateCourseRequest;
use App\Http\Resources\Courses\Course;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Support\Refusal;

/**
 * Make a course (docs/design.md EVT-1, EVT-5, AGE-4): what every class of it will share, its name, its
 * description, the defaults it gives and its lines for the age bands. A default left out is no default,
 * and zero is free. A band given no line takes part alone.
 */
final readonly class CreateCourse
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateCourseRequest  $request  The course's facts.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                        organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                        starts no band.
     */
    public function __invoke(CreateCourseRequest $request): Course|Refusal
    {
        $course = $this->courses->create($request->course());

        return $course instanceof Refusal ? $course : $this->answers->course($course);
    }
}
