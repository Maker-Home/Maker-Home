<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Support\Tasks\InstructorApplicationDetails;

/**
 * What an instructor application is for, as the API gives it on a task of the list of instructor
 * applications (docs/design.md EVT-41): the course's name.
 */
final readonly class TaskInstructorApplication
{
    /**
     * @param  string  $courseName  The name of the course the person asks to teach.
     */
    public function __construct(
        public string $courseName,
    ) {}

    /**
     * The answer for what an application is for.
     *
     * @param  InstructorApplicationDetails  $facts  What the task list found.
     */
    public static function of(InstructorApplicationDetails $facts): self
    {
        return new self($facts->courseName);
    }
}
