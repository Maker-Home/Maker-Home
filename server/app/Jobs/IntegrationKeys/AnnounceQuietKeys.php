<?php

declare(strict_types=1);

namespace App\Jobs\IntegrationKeys;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\IntegrationKeys\QuietKeyAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Announces the keys that have gone quiet and the quiet keys heard from again (docs/design.md INT-14),
 * each once. It decides nothing and stores no health: when a key last called and whether it is quiet
 * are right whether or not it has run. Safe to run twice. The integration keys part's service provider
 * schedules it daily; it takes no parameters, so a person may also schedule it. It is not a queued job:
 * the scheduler runs it in the tick.
 */
final readonly class AnnounceQuietKeys implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'integrationKeys.announceQuietKeys';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Announces each integration key that has gone quiet, and each quiet key heard from again, once.';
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
     * @param  QuietKeyAnnouncements  $announcements  Finds and announces them.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(QuietKeyAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announce();
        $log->info('Quiet integration keys announced', $announced);
    }
}
