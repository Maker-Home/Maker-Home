<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

/**
 * The ids one class is called by, so that one call is made the same way on a real class and on the practice
 * class (docs/design.md EVT-48): the class's path, its program, its instructor, and three of its
 * registrations by the practice session's names for them.
 */
final readonly class PracticeCalls
{
    /**
     * @param  string  $session  The session's path, `/api/v1/sessions/<id>`.
     * @param  string  $program  Its program's id.
     * @param  string  $teacher  Its instructor's id, the caller.
     * @param  array<string, string>  $registrations  The registrations' ids, by the practice session's name for the person.
     */
    public function __construct(
        public string $session,
        public string $program,
        public string $teacher,
        public array $registrations,
    ) {}
}
