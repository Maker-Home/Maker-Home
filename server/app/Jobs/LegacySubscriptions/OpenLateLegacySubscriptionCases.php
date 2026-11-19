<?php

declare(strict_types=1);

namespace App\Jobs\LegacySubscriptions;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\LegacySubscriptions\LegacySubscriptionsNotPaid;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Opens a case for each subscription a payment company runs itself whose payment is late past the
 * setting's days with no word from the company, once for each term (docs/design.md PAY-58). It retries
 * nothing, since the system cannot charge such a subscription, and standing follows the dates whether or
 * not it has run. Safe to run twice. The legacy subscriptions part's service provider schedules it daily;
 * it takes no parameters, so a person may also schedule it.
 */
final readonly class OpenLateLegacySubscriptionCases implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'legacySubscriptions.openLateCases';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Opens a case for each subscription at a payment company whose payment is late with no word from the company, once for each term.';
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
     * @param  LegacySubscriptionsNotPaid  $notPaid  Finds the late ones and opens their cases.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(LegacySubscriptionsNotPaid $notPaid, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($notPaid, $log): bool {
                self::openAll($notPaid, $log);

                return true;
            });

            return;
        }
        self::openAll($notPaid, $log);
    }

    /**
     * Open them, as whoever is acting.
     *
     * @param  LegacySubscriptionsNotPaid  $notPaid  Finds the late ones and opens their cases.
     * @param  LoggerInterface  $log  The log.
     */
    private static function openAll(LegacySubscriptionsNotPaid $notPaid, LoggerInterface $log): void
    {
        $log->info('Late subscription payments followed up', ['opened' => $notPaid->openLate()]);
    }
}
