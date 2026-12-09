<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Registrations\PrerequisiteCancels;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, cancels each later registration whose prerequisite class was not passed and whose window to
 * register for another class has passed, or that has no window (docs/design.md CERT-5), as the system's own
 * act, under the run's claim ({@see PrerequisiteCancels}). The registrations part's service provider
 * schedules it hourly; it takes no parameters, so a person may also schedule it. The built-in schedule sets
 * nobody acting, and the job then acts as the system, with its key as the cause (AUD-4).
 */
final readonly class CancelPrerequisitesNotPassed implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'registrations.cancelPrerequisitesNotPassed';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Cancels each registration whose prerequisite class was not completed, once the time to register for another class has passed.';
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
     * Cancel what is due.
     *
     * @param  PrerequisiteCancels  $cancels  Cancels them.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job then acts as the system.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(PrerequisiteCancels $cancels, ActorContext $actors, LoggerInterface $log): void
    {
        $counts = $actors->current() === null
            ? $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): ?array => $cancels->cancelDue())
            : $cancels->cancelDue();
        if ($counts !== null && $counts['canceled'] + $counts['refused'] > 0) {
            $log->info('Registrations whose prerequisite class was not passed settled', $counts);
        }
    }
}
