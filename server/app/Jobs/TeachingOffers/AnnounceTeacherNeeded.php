<?php

declare(strict_types=1);

namespace App\Jobs\TeachingOffers;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\TeachingOffers\TeacherNeededAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, tells of each program and each class that began to need a teacher, once while it does: the
 * hook `program.teacherNeeded` or `session.teacherNeeded` is announced, and each of the program's instructors
 * is told by it; and tells the events role of each class close to its start that still has no instructor
 * (docs/design.md EVT-18, W-51). It decides nothing derived: whether a teacher is needed is worked out
 * whenever it is asked, and the events role's list holds such a program or class whether or not this has
 * run. Safe to run twice. The teaching offers part's service provider schedules it hourly; it takes no
 * parameters, so a person may also schedule it.
 */
final readonly class AnnounceTeacherNeeded implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'teachingOffers.announceTeacherNeeded';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells the instructors of each program or class that needs a teacher, once, and the events role of each class close to its start with no instructor.';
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
     * @param  TeacherNeededAnnouncements  $announcements  Finds and claims what needs a teacher.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(TeacherNeededAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announce();
        if ($announced > 0) {
            $log->info('Teachers needed announced', ['announced' => $announced]);
        }
    }
}
