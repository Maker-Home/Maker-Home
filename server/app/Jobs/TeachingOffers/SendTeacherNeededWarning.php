<?php

declare(strict_types=1);

namespace App\Jobs\TeachingOffers;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\TeachingOffers\TeacherNeededWarning;

/**
 * Tells the events role that a class close to its start still has no instructor (docs/design.md EVT-18,
 * W-51): pushed in the transaction that claims the warning, so a claim rolled back leaves no job, and run
 * in the worker, outside any transaction, as the notifier needs.
 */
final class SendTeacherNeededWarning extends QueuedJob
{
    /**
     * @param  string  $sessionId  The session's public id.
     */
    public function __construct(public readonly string $sessionId) {}

    /**
     * Send it.
     *
     * @param  TeacherNeededWarning  $warning  Sends it.
     */
    public function handle(TeacherNeededWarning $warning): void
    {
        $warning->send($this->sessionId);
    }
}
