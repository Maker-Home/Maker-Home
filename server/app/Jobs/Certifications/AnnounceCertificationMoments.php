<?php

declare(strict_types=1);

namespace App\Jobs\Certifications;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Certifications\CertificationMoments;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, tells each holder of a certification when renewal opens, again 14 days before the end, and
 * once it has expired, each once for a period (docs/design.md CERT-8, D150). It decides nothing derived:
 * where a holding stands is worked out from its grants whenever it is asked, and a reader refuses an
 * expired certification whether or not this has run. Safe to run twice. The certifications part's
 * service provider schedules it daily; it takes no parameters, so a person may also schedule it.
 */
final readonly class AnnounceCertificationMoments implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'certifications.announceExpiry';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each holder of a certification when it can be renewed, when it ends soon and when it has expired, once each.';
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
     * @param  CertificationMoments  $moments  Finds and claims what is due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(CertificationMoments $moments, LoggerInterface $log): void
    {
        $announced = $moments->announce();
        if ($announced > 0) {
            $log->info('Certification expiry announced', ['announced' => $announced]);
        }
    }
}
