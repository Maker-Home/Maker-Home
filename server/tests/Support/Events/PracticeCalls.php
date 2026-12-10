<?php

declare(strict_types=1);

namespace Tests\Support\Events;

/**
 * The ids one class is called by, so that one call is made the same way on a real class and on the practice
 * class (docs/design.md EVT-48): the class's path, its meeting, its course, its instructor, and three of its
 * registrations by the practice class's names for them.
 */
final readonly class PracticeCalls
{
    /**
     * @param  string  $event  The class's path, `/api/v1/events/<id>`.
     * @param  string  $meeting  Its meeting's id.
     * @param  string  $course  Its course's id.
     * @param  string  $teacher  Its instructor's id, the caller.
     * @param  array<string, string>  $registrations  The registrations' ids, by the practice class's name for the person.
     */
    public function __construct(
        public string $event,
        public string $meeting,
        public string $course,
        public string $teacher,
        public array $registrations,
    ) {}
}
