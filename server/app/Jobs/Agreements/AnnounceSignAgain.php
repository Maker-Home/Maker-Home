<?php

declare(strict_types=1);

namespace App\Jobs\Agreements;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Agreements\SignAgainMoments;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, tells each person asked to sign a new version of an agreement by a day, once when the
 * version is published and again 7 days before the day (docs/design.md AGR-3). It decides nothing
 * derived: who is current is worked out from the signatures whenever it is asked, and from the day a
 * signature of an earlier version no longer counts whether or not this has run. Safe to run twice. The
 * agreements part's service provider schedules it hourly, so a version whose day is tomorrow is told
 * today; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceSignAgain implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'agreements.announceSignAgain';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each person asked to sign a new version of an agreement, once when it is published and again 7 days before the day.';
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
     * @param  SignAgainMoments  $moments  Finds and claims what is due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(SignAgainMoments $moments, LoggerInterface $log): void
    {
        $announced = $moments->announce();
        if ($announced > 0) {
            $log->info('Signing again announced', ['announced' => $announced]);
        }
    }
}
