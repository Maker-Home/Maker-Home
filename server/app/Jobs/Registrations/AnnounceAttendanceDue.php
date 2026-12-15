<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, tells of each session whose attendance came due and was not submitted, once: the hook
 * `session.attendanceDue` is announced, and each instructor of the session is told by it (docs/design.md
 * EVT-24). It decides nothing derived: whether attendance is due is worked out whenever it is asked, and
 * the events role's list holds such a session whether or not this has run. Safe to run twice, and a run
 * after a gap tells of every session that came due meanwhile. The registrations part's service provider
 * schedules it hourly; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceAttendanceDue implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'registrations.announceAttendanceDue';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells the instructors of each class whose attendance is due and not submitted, once for each class.';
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
     * @param  AttendanceDueAnnouncements  $announcements  Finds and claims what is due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(AttendanceDueAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announce();
        if ($announced > 0) {
            $log->info('Attendance due announced', ['announced' => $announced]);
        }
    }
}
