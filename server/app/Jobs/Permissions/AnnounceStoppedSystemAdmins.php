<?php

declare(strict_types=1);

namespace App\Jobs\Permissions;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Permissions\RoleNeeds;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Announces, once a day, each holding with no limit of a role that carries the global admin permission
 * that keeps working though a certification the role needs does not count for its holder
 * (docs/design.md PRM-7): `role.neededCertificationStopped`, of which the board and the other system
 * admins are told until it counts again. It decides nothing: the role keeps working whether or not this
 * has run, and every other role stops at its holder's next call. Safe to run twice: a holding is announced
 * once a day. The permissions part's service provider schedules it daily; it takes no parameters, so a
 * person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class AnnounceStoppedSystemAdmins implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'permissions.announceStoppedSystemAdmins';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells the board and the other system admins, once a day, of each system admin whose certification their role needs has expired.';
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
     * Announce.
     *
     * @param  RoleNeeds  $needs  Finds and announces them.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(RoleNeeds $needs, LoggerInterface $log): void
    {
        $log->info('Stopped system admins announced', ['announced' => $needs->announceStoppedSystemAdmins()]);
    }
}
