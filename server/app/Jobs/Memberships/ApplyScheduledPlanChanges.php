<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Memberships\MembershipPlanChanges;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Marks applied each change of plan scheduled for a billing day that has come, and announces it once
 * (docs/design.md MEM-7, PAY-41). It decides nothing the plan on a day waits for: the plan is worked out
 * from the change from its day whether or not this has run. Safe to run twice, and a run after days without
 * one applies what those days brought. The memberships part's service provider schedules it daily at
 * midnight in the organization's time zone; it takes no parameters, so a person may also schedule it. It is
 * not a queued job: the scheduler runs it in the tick.
 */
final readonly class ApplyScheduledPlanChanges implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'memberships.applyScheduledPlanChanges';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Applies each change of plan scheduled for a billing day that has come, and announces it, once.';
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
     * Apply them.
     *
     * @param  MembershipPlanChanges  $changes  Finds and applies them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(MembershipPlanChanges $changes, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($changes, $log): bool {
                self::applyAll($changes, $log);

                return true;
            });

            return;
        }
        self::applyAll($changes, $log);
    }

    /**
     * Apply them, as whoever is acting.
     *
     * @param  MembershipPlanChanges  $changes  Finds and applies them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function applyAll(MembershipPlanChanges $changes, LoggerInterface $log): void
    {
        $applied = $changes->applyDue();
        $log->info('Scheduled changes of plan applied', ['applied' => $applied]);
    }
}
