<?php

declare(strict_types=1);

namespace App\Jobs\InstructorPay;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\InstructorPay\EarningDetailsListener;
use App\Services\InstructorPay\PersonEarnings;

/**
 * Works out again what the instructors of some classes earned (docs/design.md INS-4), after a fact their
 * figures are worked from changed: pushed in the change's own transaction by the part's listener
 * ({@see EarningDetailsListener}), so the job exists if and only if the change did. Each class is worked out
 * under its own lock, and a line is added only where an instructor's figure differs from what their lines
 * total, so run twice it adds nothing the second time. It carries the classes' public ids and nothing else.
 */
final class WorkOutPersonEarnings extends QueuedJob
{
    /**
     * @param  list<string>  $sessionIds  The classes' public ids.
     */
    public function __construct(
        public readonly array $sessionIds,
    ) {}

    /**
     * Work each class out again.
     *
     * @param  PersonEarnings  $earnings  Works a class out again.
     */
    public function handle(PersonEarnings $earnings): void
    {
        foreach ($this->sessionIds as $sessionId) {
            $earnings->workOutAgain($sessionId);
        }
    }
}
