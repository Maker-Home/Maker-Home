<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Support\Contract\Example;
use App\Support\Tasks\InstructorApplicationDetails;

/**
 * What an instructor application is for, as the API gives it on a task of the list of instructor
 * applications (EVT-41): the program's name.
 */
#[Example(['programName' => 'CNC router basics'])]
final readonly class TaskInstructorApplication
{
    /**
     * @param  string  $programName  The name of the program the person asks to teach.
     */
    public function __construct(
        public string $programName,
    ) {}

    /**
     * The answer for what an application is for.
     *
     * @param  InstructorApplicationDetails  $facts  What the task list found.
     */
    public static function of(InstructorApplicationDetails $facts): self
    {
        return new self($facts->programName);
    }
}
