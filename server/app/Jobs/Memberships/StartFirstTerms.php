<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipDays;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Starts the first terms that waited for a course and are due (docs/design.md MEM-24): each whose limit on the
 * first term's start has run, on the limit's day, and each whose holder completes the course and whose start the
 * listener missed, on the day it runs ({@see FirstTermStarts::startDue()}). Safe to run twice, and a run after days
 * without one starts each term on the day it was due, never the day it runs.
 * The memberships part's service provider schedules it daily at midnight in the organization's time zone; it
 * takes no parameters, so a person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class StartFirstTerms implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'memberships.startFirstTerms';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Starts each first term that waited for a course whose limit has run, or whose holder completed the course, once.';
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
     * Start them.
     *
     * @param  FirstTermStarts  $starts  Finds and starts them.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(FirstTermStarts $starts, MembershipDays $days, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($starts, $days, $log): bool {
                self::startAll($starts, $days, $log);

                return true;
            });

            return;
        }
        self::startAll($starts, $days, $log);
    }

    /**
     * Start them, as whoever is acting.
     *
     * @param  FirstTermStarts  $starts  Finds and starts them.
     * @param  MembershipDays  $days  Today.
     * @param  LoggerInterface  $log  The log.
     */
    private static function startAll(FirstTermStarts $starts, MembershipDays $days, LoggerInterface $log): void
    {
        $started = $starts->startDue($days->today());
        $log->info('First terms that waited for a course started', ['started' => $started]);
    }
}
