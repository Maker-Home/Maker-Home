<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * What the form that schedules a class needs, in one read (docs/design.md EVT-11, POR-12, EVT-25): the
 * courses the person is an instructor of and may schedule, and the areas a class may be held in. A person
 * on no course's list is given neither.
 */
final readonly class ClassSchedulingOptions
{
    /**
     * @param  list<SchedulableCourse>  $courses  The courses the person is on the list of instructors of, not retired, by name; empty for none.
     * @param  list<Reference>  $areas  The areas a class may be held in, not retired, by name; empty where there is no course.
     */
    public function __construct(
        public array $courses,
        #[References('area')] public array $areas,
    ) {}
}
