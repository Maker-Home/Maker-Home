<?php

declare(strict_types=1);

namespace App\Jobs\Referrals;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Referrals\ReferralSettling;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Settles each referral that has qualified and gives its reward once (docs/design.md REF-3, REF-4). It
 * decides nothing a referral's standing waits for: where a referral stands is worked out at each read whether
 * or not this has run, and it writes only the settlement and the reward. Safe to run twice, or twice at once,
 * and a run after days without one settles what those days brought within the window. The referrals part's
 * service provider schedules it daily at midnight in the organization's time zone; it takes no parameters, so
 * a person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class SettleReferrals implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'referrals.settleReferrals';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Settles each referral that has qualified, and gives the referring member its reward, once.';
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
     * Settle them.
     *
     * @param  ReferralSettling  $settling  Finds and settles them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ReferralSettling $settling, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($settling, $log): bool {
                self::settleAll($settling, $log);

                return true;
            });

            return;
        }
        self::settleAll($settling, $log);
    }

    /**
     * Settle them, as whoever is acting.
     *
     * @param  ReferralSettling  $settling  Finds and settles them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function settleAll(ReferralSettling $settling, LoggerInterface $log): void
    {
        $log->info('Referrals settled', ['settled' => $settling->settleDue()]);
    }
}
