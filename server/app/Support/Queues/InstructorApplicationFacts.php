<?php

declare(strict_types=1);

namespace App\Support\Queues;

/**
 * What an item of the queue of instructor applications is for (docs/design.md EVT-41, QUE-2): the course's
 * name. Computed when the item is read.
 */
final readonly class InstructorApplicationFacts
{
    /**
     * @param  string  $courseName  The name of the course the person asks to teach.
     */
    public function __construct(
        public string $courseName,
    ) {}
}
