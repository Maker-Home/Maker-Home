<?php

declare(strict_types=1);

namespace App\Support\Tasks;

/**
 * What a task of the list of instructor applications is for (docs/design.md EVT-41, QUE-2): the course's
 * name. Computed when the task is read.
 */
final readonly class InstructorApplicationDetails
{
    /**
     * @param  string  $courseName  The name of the course the person asks to teach.
     */
    public function __construct(
        public string $courseName,
    ) {}
}
