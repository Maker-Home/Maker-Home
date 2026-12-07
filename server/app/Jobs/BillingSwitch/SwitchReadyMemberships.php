<?php

declare(strict_types=1);

namespace App\Jobs\BillingSwitch;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\BillingSwitch\AutomaticBillerSwitches;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Switches to this system every membership the import source bills that is ready, once an admin has
 * turned the automatic switch on (docs/design.md MIG-16): the work is {@see AutomaticBillerSwitches}'s,
 * which decides nothing itself and switches by the admin's own step, under its locks. Only production
 * reads the setting; everywhere else the job does nothing. Safe to run twice at once and to stop part way.
 * The billing switch part's service provider schedules it hourly at half past, and the scheduler runs it in the tick,
 * as the system (AUD-4), with no key or token and nothing asked of a person; it takes no parameters, so a
 * person may also schedule it.
 */
final readonly class SwitchReadyMemberships implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billingSwitch.switchReadyMemberships';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Switches each membership the old system bills that is ready to billing here, once the automatic switch is on, in production only.';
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
     * Switch the ready memberships as the system: as the system for a person where their schedule runs it.
     *
     * @param  AutomaticBillerSwitches  $switches  Switches them.
     * @param  ActorContext  $actors  Who acts.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(AutomaticBillerSwitches $switches, ActorContext $actors, LoggerInterface $log): void
    {
        $tally = $actors->current()?->type !== ActorType::System
            ? $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): ?array => $switches->work())
            : $switches->work();
        if ($tally !== null) {
            $log->info('The hour\'s automatic switch ended', $tally);
        }
    }
}
