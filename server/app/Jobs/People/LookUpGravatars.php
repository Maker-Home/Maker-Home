<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\People\PersonGravatars;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;

/**
 * Looks up the Gravatar of the people due (docs/design.md MEM-13, SEC-65): at most fifty a run, by the
 * hash of each one's address alone, and keeps each picture, or the answer that there is none, for seven
 * days ({@see PersonGravatars}). Each run first removes what was kept of people who may no longer be
 * looked up. It decides nothing derived: who is due is worked out from what is on file at each run, and a
 * second run inside seven days asks nobody again. The person profile part's service provider schedules it every
 * ten minutes; it takes no parameters, so a person may also schedule it, or run it by hand. It is not a
 * queued job: the scheduler runs it in the tick, and a run started while another is at work finds the
 * first's lock and asks nobody.
 */
final readonly class LookUpGravatars implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'people.lookUpGravatars';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Looks up the Gravatar of people who gave no photo, a bounded number each run, and removes those no longer looked up.';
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
     * Look up the people due.
     *
     * @param  PersonGravatars  $gravatars  Finds who is due, asks and keeps.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(PersonGravatars $gravatars, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($gravatars): bool {
                $gravatars->lookUpDue();

                return true;
            });

            return;
        }
        $gravatars->lookUpDue();
    }
}
