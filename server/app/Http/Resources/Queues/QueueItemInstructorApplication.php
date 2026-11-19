<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Support\Queues\InstructorApplicationFacts;

/**
 * What an instructor application is for, as the API gives it on an item of the queue of instructor
 * applications (docs/design.md EVT-41): the course's name.
 */
final readonly class QueueItemInstructorApplication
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
     * @param  InstructorApplicationFacts  $facts  What the queue found.
     */
    public static function of(InstructorApplicationFacts $facts): self
    {
        return new self($facts->courseName);
    }
}
