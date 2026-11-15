<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Billing\DueAccounts;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Pushes a job that bills each account due today (docs/design.md PAY-6, PAY-33; decision 31 of the plan),
 * from the hour of the organization's day a setting gives. It decides nothing: the billing schedule says
 * who has something due. Safe to run twice, and a day it missed is billed by its next run. The billing
 * part's service provider schedules it hourly; it takes no parameters, so a person may also schedule it.
 */
final readonly class ChargeDueAccounts implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billing.chargeDueAccounts';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Bills each account with something due today, once the hour has come.';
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
     * Push each account's job.
     *
     * @param  DueAccounts  $accounts  Finds the accounts due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(DueAccounts $accounts, LoggerInterface $log): void
    {
        $log->info('Accounts due pushed', ['payers' => $accounts->pushDue()]);
    }
}
