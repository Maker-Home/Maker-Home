<?php

declare(strict_types=1);

namespace App\Jobs\Agreements;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Agreements\ExpiringSignatureMoments;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, tells each person whose signature of an agreement runs out within the days ahead the
 * agreements part's setting gives, once for the day it runs out, while the setting that turns it on is on
 * (docs/design.md AGR-10). It decides nothing derived: who is current is worked out from the signatures
 * whenever it is asked, and a signature stops counting at the end of its lifetime whether or not this has
 * run. Safe to run twice. The agreements part's service provider schedules it daily, in the organization's
 * time zone; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceExpiringSignatures implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'agreements.announceExpiringSignatures';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each person whose signature of an agreement runs out within the days the setting agreementsExpiringNoticeDays gives, once, while agreementsExpiringNoticesEnabled is on.';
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
     * @param  ExpiringSignatureMoments  $moments  Finds and claims what is due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ExpiringSignatureMoments $moments, LoggerInterface $log): void
    {
        $announced = $moments->announce();
        if ($announced > 0) {
            $log->info('Expiring signatures announced', ['announced' => $announced]);
        }
    }
}
