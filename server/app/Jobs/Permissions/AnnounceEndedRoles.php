<?php

declare(strict_types=1);

namespace App\Jobs\Permissions;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Permissions\RoleAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Announces each holding of a role that reached its end date (docs/design.md section 6.3, PRM-6),
 * `role.ended`, once. It decides nothing: a holding stops giving anything at its end whether or not this
 * has run. Safe to run twice. The permissions part's service provider schedules it daily; it takes no
 * parameters, so a person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class AnnounceEndedRoles implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'permissions.announceEndedRoles';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Announces each role a person held that reached its end date, once.';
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
     * @param  RoleAnnouncements  $announcements  Finds and announces them.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(RoleAnnouncements $announcements, LoggerInterface $log): void
    {
        $log->info('Ended roles announced', ['announced' => $announcements->announceReachedEnds()]);
    }
}
