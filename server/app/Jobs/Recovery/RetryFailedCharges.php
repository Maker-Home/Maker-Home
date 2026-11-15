<?php

declare(strict_types=1);

namespace App\Jobs\Recovery;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, orders the retries of the cases of failed payments that are due (docs/design.md PAY-21, D63;
 * decision 31 of the plan): of each open case held by no admin whose latest failure may work later, the
 * retry day of the setting that has come and was not tried ({@see RecoveryRetries::retryDue()}). It decides
 * nothing derived: where a case stands is asked as it runs. Safe to run twice: a retry is ordered under a
 * key made from the case and its day, so a second run orders nothing more. It calls no plugin: the worker
 * carries each charge out. The recovery part's service provider schedules it; it takes no parameters, so
 * a person may also schedule it, or run it by hand.
 */
final readonly class RetryFailedCharges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'recovery.retryFailedCharges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tries again, on their days, the payments that failed for a reason that may work later.';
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
     * Order the retries that are due.
     *
     * @param  RecoveryRetries  $retries  Orders them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(RecoveryRetries $retries, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::key()), static function () use ($retries, $log): bool {
                self::retry($retries, $log);

                return true;
            });

            return;
        }
        self::retry($retries, $log);
    }

    /**
     * Order them, as whoever is acting.
     *
     * @param  RecoveryRetries  $retries  Orders them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function retry(RecoveryRetries $retries, LoggerInterface $log): void
    {
        $ordered = $retries->retryDue();
        if ($ordered > 0) {
            $log->info('Retries of failed payments ordered', ['retries' => $ordered]);
        }
    }
}
