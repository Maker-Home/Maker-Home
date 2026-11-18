<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Resources\Events\ClassSchedulingOptions;
use App\Http\Resources\Events\SchedulableCourse;
use App\Models\People\Person;
use App\Services\Events\ClassScheduling;
use App\Support\EventGround\CourseFacts;

/**
 * Read what the form that schedules a class needs, in one read (docs/design.md EVT-11, POR-12, EVT-25): the
 * courses the person is an instructor of and may schedule, not retired, each with its id, its name and
 * the length of a meeting of it where it states one, and the areas a class may be held in, not retired.
 * A person on no course's list is given neither. A person reads their own alone: another person's id is
 * answered as an id that names nobody (R129).
 */
final readonly class ReadClassScheduling
{
    /**
     * @param  ClassScheduling  $scheduling  The courses and the areas.
     */
    public function __construct(private ClassScheduling $scheduling) {}

    /**
     * What the form needs.
     *
     * @param  Person  $personId  The person the path named, the caller.
     */
    public function __invoke(Person $personId): ClassSchedulingOptions
    {
        $courses = $this->scheduling->coursesOf($personId);

        return new ClassSchedulingOptions(
            array_map(static fn (CourseFacts $course): SchedulableCourse => SchedulableCourse::of($course), $courses),
            $this->scheduling->areasFor($courses),
        );
    }
}
