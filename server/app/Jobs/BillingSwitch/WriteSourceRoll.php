<?php

declare(strict_types=1);

namespace App\Jobs\BillingSwitch;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\BillingSwitch\SourceRollWrites;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Writes the import source's member roll to match what this system says it should show, while the roll
 * is still read (docs/design.md MIG-42): each item of the queue Out of step with the source, as
 * {@see SourceRollWrites} says. It decides nothing: the roll does. Only production writes; everywhere else
 * the source's guard refuses the first write before the source is asked, and the job stops. Safe to run
 * twice at once and to stop part way. The billing switch part's service provider schedules it hourly, and
 * the scheduler runs it in the tick, as the system (AUD-4), with no key or token and nothing asked of a person; it
 * takes no parameters, so a person may also schedule it.
 */
final readonly class WriteSourceRoll implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billingSwitch.writeSourceRoll';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Writes the old system\'s member roll to match each person this system bills, in production only.';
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
     * Write the roll as the system: as the system for a person where their schedule runs it.
     *
     * @param  SourceRollWrites  $writes  Writes it.
     * @param  ActorContext  $actors  Who acts.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(SourceRollWrites $writes, ActorContext $actors, LoggerInterface $log): void
    {
        $tally = $actors->current()?->type !== ActorType::System
            ? $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): array => $writes->work())
            : $writes->work();
        $log->info('The hour\'s writes of the source\'s roll ended', $tally);
    }
}
