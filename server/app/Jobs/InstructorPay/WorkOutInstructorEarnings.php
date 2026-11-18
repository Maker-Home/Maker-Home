<?php

declare(strict_types=1);

namespace App\Jobs\InstructorPay;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\InstructorPay\EarningFactsListener;
use App\Services\InstructorPay\InstructorEarnings;

/**
 * Works out again what the instructors of some classes earned (docs/design.md INS-4), after a fact their
 * figures are worked from changed: pushed in the change's own transaction by the part's listener
 * ({@see EarningFactsListener}), so the job exists if and only if the change did. Each class is worked out
 * under its own lock, and a line is added only where an instructor's figure differs from what their lines
 * total, so run twice it adds nothing the second time. It carries the classes' public ids and nothing else.
 */
final class WorkOutInstructorEarnings extends QueuedJob
{
    /**
     * @param  list<string>  $eventIds  The classes' public ids.
     */
    public function __construct(
        public readonly array $eventIds,
    ) {}

    /**
     * Work each class out again.
     *
     * @param  InstructorEarnings  $earnings  Works a class out again.
     */
    public function handle(InstructorEarnings $earnings): void
    {
        foreach ($this->eventIds as $eventId) {
            $earnings->workOutAgain($eventId);
        }
    }
}
