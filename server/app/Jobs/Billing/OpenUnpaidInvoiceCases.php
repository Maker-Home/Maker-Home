<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Billing\UnpaidRenewalInvoices;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, opens a case of a failed payment for each renewal by invoice still not paid the day after its
 * due day, once for each term (docs/design.md PAY-22), by {@see UnpaidRenewalInvoices}. It charges nothing
 * and decides nothing derived: what is owed and whether a term has ended are asked as it runs, and a line
 * a case has held opens none again, so a second run opens nothing twice. The billing part schedules it
 * daily, at the start of the organization's day, from its service provider; it takes no parameters, so a
 * person may also schedule it, or run it by hand.
 */
final readonly class OpenUnpaidInvoiceCases implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billing.openUnpaidInvoiceCases';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Opens a recovery case for each renewal invoice still not paid the day after its due day, once for each term.';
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
     * Open the cases.
     *
     * @param  UnpaidRenewalInvoices  $unpaid  Finds the invoices not paid and opens their cases.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(UnpaidRenewalInvoices $unpaid, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($unpaid, $log): bool {
                self::openAll($unpaid, $log);

                return true;
            });

            return;
        }
        self::openAll($unpaid, $log);
    }

    /**
     * Open them, as whoever is acting.
     *
     * @param  UnpaidRenewalInvoices  $unpaid  Opens them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function openAll(UnpaidRenewalInvoices $unpaid, LoggerInterface $log): void
    {
        $opened = $unpaid->openDue();
        if ($opened > 0) {
            $log->info('Renewals by invoice not paid followed up', ['lines' => $opened]);
        }
    }
}
