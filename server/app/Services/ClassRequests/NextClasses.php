<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Http\Resources\ClassRequests\ClassSummary;
use App\Models\Courses\Course;
use App\Services\Events\EventRepository;

/**
 * The next class of each of some courses (docs/design.md EVT-17, CERT-8): its coming class that starts
 * first ({@see ClassRequestReader::comingClassOf()}), by its id, its course's name and the start of its
 * first meeting. A course's answer and a certification's refresher both give it so, read for a whole list
 * in two statements whatever its length.
 */
final readonly class NextClasses
{
    /**
     * @param  ClassRequestReader  $classes  Each course's coming class.
     * @param  EventRepository  $events  The classes' meetings.
     */
    public function __construct(
        private ClassRequestReader $classes,
        private EventRepository $events,
    ) {}

    /**
     * The next class of each course.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @return array<int, ClassSummary> By the courses' row keys; a course with no class coming is left out.
     */
    public function of(array $courses): array
    {
        $coming = $this->classes->comingClassesOf(array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses))));
        if ($coming === []) {
            return [];
        }
        $meetings = $this->events->meetingsOf(array_values($coming));
        $next = [];
        foreach ($courses as $course) {
            $event = $coming[$course->id] ?? null;
            if ($event !== null) {
                $next[$course->id] = new ClassSummary($event->publicId(), $course->name, ($meetings[$event->id] ?? [])[0]->starts_at ?? null);
            }
        }

        return $next;
    }
}
