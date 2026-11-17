<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Billing\ComingCharges;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Tells a yearly renewal coming, and a saved card that runs out before its renewal, each once
 * (docs/design.md PAY-20; decision 31 of the plan). It decides nothing: the billing schedule says when
 * each renews. Safe to run twice. The billing part's service provider schedules it daily; it takes no
 * parameters, so a person may also schedule it.
 */
final readonly class AnnounceComingCharges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billing.announceComingCharges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Announces each upcoming yearly renewal, and each saved card that expires before its renewal, once.';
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
     * @param  ComingCharges  $coming  Finds and announces what is coming.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ComingCharges $coming, LoggerInterface $log): void
    {
        $log->info('Coming charges announced', $coming->announce());
    }
}
