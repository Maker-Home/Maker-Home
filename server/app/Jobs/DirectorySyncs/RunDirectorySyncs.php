<?php

declare(strict_types=1);

namespace App\Jobs\DirectorySyncs;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Keeps each directory sync to its set of people (docs/design.md SLK-4, D96, SLK-11): adds the people
 * who qualify, removes those who no longer do, at most a set number in one run, and tells who must be
 * told ({@see DirectorySyncRuns}). It decides nothing derived: who qualifies is the set's answer, asked each
 * run, and who is in the channel is the chat service's. Safe to run twice: a person added is recorded,
 * and one removed is no longer there. The channels part's service provider schedules it every ten
 * minutes; it takes no parameters, so a person may also schedule it, or run it by hand. It is not a
 * queued job: the scheduler runs it in the tick, and the bound on removals keeps it short. A run that
 * meets another at work on a channel, by the schedule, a person's row or by hand, leaves that channel.
 */
final readonly class RunDirectorySyncs implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'directorySyncs.run';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Adds the people who qualify to each directory sync and removes those who no longer do, a bounded number each run.';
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
     * Keep every channel to its set.
     *
     * @param  DirectorySyncRuns  $syncs  Keeps them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(DirectorySyncRuns $syncs, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($syncs, $log): bool {
                self::sync($syncs, $log);

                return true;
            });

            return;
        }
        self::sync($syncs, $log);
    }

    /**
     * Keep them, as whoever is acting.
     *
     * @param  DirectorySyncRuns  $syncs  Keeps them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function sync(DirectorySyncRuns $syncs, LoggerInterface $log): void
    {
        $log->info('Directory syncs kept to their sets', ['channels' => $syncs->syncAll()]);
    }
}
