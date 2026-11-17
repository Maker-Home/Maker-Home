<?php

declare(strict_types=1);

namespace App\Jobs\ShadowBilling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\ShadowBilling\ShadowBillingRun;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Writes what this system would have charged today for each membership the import source bills
 * (docs/design.md MIG-15), and charges nothing. It decides nothing: the billing schedule says what falls
 * due. Safe to run twice, and a day it missed is written by its next run. The shadow billing part's
 * service provider schedules it daily; it takes no parameters, so a person may also schedule it.
 */
final readonly class WorkShadowBilling implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'shadowBilling.work';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Records what each membership billed by the import source would have been charged today, and charges nothing.';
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
     * Write today's shadow charges.
     *
     * @param  ShadowBillingRun  $run  Writes them.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ShadowBillingRun $run, LoggerInterface $log): void
    {
        $log->info('Shadow charges written', $run->work());
    }
}
