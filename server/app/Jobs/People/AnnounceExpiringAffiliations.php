<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\People\AffiliationNotices;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, tells each affiliation for a lower price that holds and runs out within the setting's days to the
 * person who holds it, once for each affiliation (docs/design.md MEM-23). It decides nothing derived: an affiliation
 * holds or not by its day whenever it is asked, whether or not this has run. Safe to run twice. The people
 * part's affiliations schedule it daily; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceExpiringAffiliations implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'people.announceExpiringAffiliations';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each person whose affiliation for a lower price runs out soon, once for each affiliation.';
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
     * @param  AffiliationNotices  $notices  Finds and claims what is coming.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(AffiliationNotices $notices, LoggerInterface $log): void
    {
        $claimed = $notices->announce();
        if ($claimed > 0) {
            $log->info('Affiliations running out announced', ['notices' => $claimed]);
        }
    }
}
