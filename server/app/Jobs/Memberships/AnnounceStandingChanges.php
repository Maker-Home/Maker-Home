<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Memberships\MembershipAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Announces the changes of standing the dates have made true (docs/design.md MEM-6, section 6.3):
 * started, grace, lapsed, paused and resumed, each once. It decides nothing and stores no standing;
 * standing is right whether or not it has run. Safe to run twice: a change already announced is not
 * announced again. The memberships part's service provider schedules it daily; it takes no parameters,
 * so a person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class AnnounceStandingChanges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'memberships.announceStandingChanges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Announces each membership that started, entered grace, lapsed, was paused or resumed in the last week, once.';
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
     * @param  MembershipAnnouncements  $announcements  Finds and announces the changes.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(MembershipAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announceChanges();
        $log->info('Membership standing changes announced', ['announced' => $announced, 'lookBackDays' => MembershipAnnouncements::LOOK_BACK_DAYS]);
    }
}
