<?php

declare(strict_types=1);

namespace App\Jobs\Sessions;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Sessions\SessionRepeats;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, makes the next sessions of each recurrence that never ends, so each keeps its sessions made the
 * setting's days ahead of today where the organization is (docs/design.md EVT-15): each a copy of its run's
 * last session that is not canceled, as a repeat makes them ({@see SessionRepeats::makeAhead()}). The runs are
 * found in a fixed number of statements however many there are, and a run that needs nothing costs nothing
 * more. Each run is made in a transaction of its own, so one run that fails leaves the others made; each
 * failure is logged at error with its run, and the first is thrown once every run has been tried. No date
 * already gone is made, and the setting's days ahead are 366 at most.
 *
 * Where a repeat would be refused (a clash in the area, a published session nobody would teach, an area,
 * program or category retired, a picture that cannot be read or kept now, a run with every event canceled)
 * none of the run's events is made, and the job logs it at error with the run's first event, the day and
 * the refusal, so the alert and the system faults list carry it (LOG-5, QUE-2), on every run until an
 * admin settles it or ends the rule. It decides nothing derived: run twice on one day, the second run makes
 * nothing. The events part's service provider schedules it daily; it takes no parameters, so a person may
 * also schedule it.
 */
final readonly class MakeRecurringSessions implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'events.makeRecurringSessions';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Makes the next events of each event that repeats with no end, so its events are made the set number of days ahead.';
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
     * Make the next sessions of every run that needs them.
     *
     * @param  SessionRepeats  $repeats  Finds the runs and makes their sessions.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     *
     * @throws \Throwable The first failure of a run, once every other run has been made.
     */
    public function handle(SessionRepeats $repeats, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($repeats, $log): bool {
                self::makeAll($repeats, $log);

                return true;
            });

            return;
        }
        self::makeAll($repeats, $log);
    }

    /**
     * Make them, as whoever is acting.
     *
     * @param  SessionRepeats  $repeats  Finds the runs and makes their sessions.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \Throwable The first failure of a run, once every other run has been made.
     */
    private static function makeAll(SessionRepeats $repeats, LoggerInterface $log): void
    {
        $through = $repeats->aheadThrough();
        $failure = null;
        foreach ($repeats->runsDue($through) as $firstOfRun => $sessionId) {
            try {
                [$day, $made] = $repeats->makeAhead($firstOfRun, $through);
            } catch (\Throwable $thrown) {
                // Logged with its run, since only the first is thrown at the end.
                $log->error('The events of a recurrence that never ends could not be made', ['sessionId' => $sessionId, 'exception' => $thrown]);
                $failure ??= $thrown;

                continue;
            }
            if ($made instanceof Refusal) {
                $log->error('An event of a recurrence that never ends was not made', ['sessionId' => $sessionId, 'day' => $day, 'code' => $made->code->value, 'words' => $made->message]);
            } elseif ($made !== []) {
                $log->info('Events of a recurrence that never ends were made', ['sessionId' => $sessionId, 'sessions' => count($made)]);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
