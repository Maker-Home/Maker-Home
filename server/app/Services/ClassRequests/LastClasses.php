<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Http\Resources\ClassRequests\ClassSummary;
use App\Models\Courses\Course;
use Carbon\CarbonImmutable;

/**
 * The last class of each of some courses (docs/design.md EVT-17, EVT-20): of its started classes
 * ({@see ClassRequestReader::startedClasses()}), the one whose first meeting started last, by its id, its
 * course's name and that start. It mirrors {@see NextClasses}, and a whole page of courses is read in one
 * statement whatever its length.
 */
final readonly class LastClasses
{
    /**
     * @param  ClassRequestReader  $classes  Each course's started classes.
     */
    public function __construct(
        private ClassRequestReader $classes,
    ) {}

    /**
     * The last class of each course.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @return array<int, ClassSummary> By the courses' row keys; a course with no class started is left out.
     */
    public function of(array $courses): array
    {
        $keys = array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses)));
        if ($keys === []) {
            return [];
        }
        $started = [];
        foreach ($this->classes->startedClasses()->whereIn('events.course_id', $keys)
            ->selectRaw('distinct on (events.course_id) events.*, first_meetings.first_start')
            ->orderBy('events.course_id')->orderByDesc('first_meetings.first_start')->orderByDesc('events.id')->get() as $event) {
            $started[(int) $event->course_id] = $event;
        }
        $last = [];
        foreach ($courses as $course) {
            $event = $started[$course->id] ?? null;
            if ($event !== null) {
                $last[$course->id] = new ClassSummary($event->publicId(), $course->name, CarbonImmutable::parse((string) $event->getAttribute('first_start')));
            }
        }

        return $last;
    }
}
