<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\People\AgeBandNotices;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, tells each birthday that moves a person into another age band, the setting's days ahead, to
 * the person and their guardians, once for each change of band (docs/design.md AGE-7). It decides nothing
 * derived: the band is worked out from the date of birth whenever it is asked, and the rules move on the
 * day whether or not this has run. Safe to run twice. The people part's service provider schedules it
 * daily; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceAgeBandChanges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'people.announceAgeBandChanges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each person, and their guardians, ahead of a birthday that moves them into another age group, once.';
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
     * @param  AgeBandNotices  $notices  Finds and claims what is coming.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(AgeBandNotices $notices, LoggerInterface $log): void
    {
        $claimed = $notices->announce();
        if ($claimed > 0) {
            $log->info('Coming changes of age group announced', ['notices' => $claimed]);
        }
    }
}
