<?php

declare(strict_types=1);

namespace App\Jobs\Access;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Access\UnlockMoments;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every minute, queues an announcement for each moment of the minute after next at which a door or a tool
 * begins or stops being kept unlocked, for a session or by an admin's unlock (docs/design.md HW-7, EVT-39,
 * HW-16), each to be made at its own second ({@see UnlockMoments}). It changes nothing, calls no
 * outside system and messages nobody: the hooks go to the hardware there, and to the subscriptions an admin
 * set up. A run by hand queues a window twice, which costs one more read of the hardware there. The access
 * part's service provider schedules it; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceUnlockChanges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'access.announceUnlockChanges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells the hardware at each door or tool when it is unlocked or locked by the clock, at that second.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Queue the window's moments.
     *
     * @param  UnlockMoments  $moments  Finds and queues each moment.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(UnlockMoments $moments, LoggerInterface $log): void
    {
        $queued = $moments->queueWindow();
        if ($queued > 0) {
            $log->info('Unlock changes queued', ['queued' => $queued]);
        }
    }
}
