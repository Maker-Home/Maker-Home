<?php

declare(strict_types=1);

namespace App\Jobs\Recovery;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Recovery\RecoveryMoments;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, announces the moments of the cases of failed payments that have come, each once
 * (docs/design.md PAY-22, PAY-23, PAY-26, PAY-28, PAY-29; decision 31 of the plan): a case over, a case
 * that needs a personal contact, the final notice before grace ends, and the start of the come-back after
 * a lapse ({@see RecoveryMoments}). It decides nothing derived: where each case stands is asked as it
 * runs, and each moment is claimed so a second run tells nobody twice. The recovery part schedules it,
 * from its service provider; it takes no parameters, so a person may also schedule it, or run it by hand.
 */
final readonly class AnnounceRecoveryMoments implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'recovery.announceRecoveryMoments';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells, once each, that a payment problem is over, needs a personal contact, or is near the end of its grace period, and starts the come-back messages after a lapse.';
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
     * Announce what has come.
     *
     * @param  RecoveryMoments  $moments  Announces them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(RecoveryMoments $moments, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($moments, $log): bool {
                self::announce($moments, $log);

                return true;
            });

            return;
        }
        self::announce($moments, $log);
    }

    /**
     * Announce them, as whoever is acting.
     *
     * @param  RecoveryMoments  $moments  Announces them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function announce(RecoveryMoments $moments, LoggerInterface $log): void
    {
        $announced = $moments->announceDue();
        if ($announced > 0) {
            $log->info('Moments of failed payments announced', ['moments' => $announced]);
        }
    }
}
