<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\ActorContext;
use App\Contracts\DeferredStepScheduler;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Enums\Scheduling\Schedule;
use App\Jobs\Scheduling\RunDeferredSteps;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Database\ForegroundStepScheduler;
use App\Services\Database\MigrationCatalogue;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;

/**
 * Puts a migration's deferred steps on their way as a one-off scheduled job that the scheduler's next
 * tick runs in the background (docs/design.md OPS-11, OPS-12, D162): the scheduling part's binding of
 * {@see DeferredStepScheduler}, in place of the database part's own, which runs them at once.
 *
 * The scheduler's process knows only the application's own migrations folder. A migration whose file is
 * anywhere else, in a folder `--path` gave the command that asks, would be unknown to it: its steps are
 * not left to the scheduler but run now, in the process that asked, as the database part's own binding
 * runs them ({@see ForegroundStepScheduler}), and the lines say so.
 *
 * A migration whose steps already wait on a one-off row asking the same is not given a second one: the
 * row there is the one the tick runs, so an upgrade run again before the tick schedules nothing twice.
 *
 * The row is the system scheduling for itself, so it names nobody. It is written as the actor already
 * acting, when there is one, and otherwise as the system, caused by the migration: `mh db upgrade` and
 * `mh db redefer` are run on the server for no one person.
 */
final readonly class ScheduledDeferredSteps implements DeferredStepScheduler
{
    /**
     * @param  ScheduledJobs  $jobs  Makes the row.
     * @param  ActorContext  $actors  Who is acting.
     * @param  ConnectionResolverInterface  $connections  The row's transaction. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now, the row's time.
     * @param  Repository  $context  Laravel's Context, which holds the command run's request id.
     * @param  MigrationCatalogue  $catalogue  Where the migration's file is.
     * @param  ForegroundStepScheduler  $foreground  Runs the steps of a migration the scheduler cannot see.
     * @param  string  $everyProcessFolder  The application's own migrations folder, which every process
     *                                      reads.
     */
    public function __construct(
        private ScheduledJobs $jobs,
        private ActorContext $actors,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private Repository $context,
        private MigrationCatalogue $catalogue,
        private ForegroundStepScheduler $foreground,
        private string $everyProcessFolder,
    ) {}

    /**
     * Schedule the migration's steps for the next tick.
     *
     * @param  string  $migration  The migration's name.
     * @param  bool  $everyStepAgain  Whether every step and the cleanup run again.
     * @return list<string>
     *
     * @throws \LogicException When the job refuses arguments it declares, which is a defect.
     */
    #[\Override]
    public function schedule(string $migration, bool $everyStepAgain = false): array
    {
        if (! $this->inEveryProcess($migration)) {
            return [
                "The migration {$migration} is not in the application's migrations folder, which is the one the scheduler reads, so its deferred steps were not scheduled.",
                ...$this->foreground->schedule($migration, $everyStepAgain),
            ];
        }
        $parameters = ['migration' => $migration];
        if ($everyStepAgain) {
            $parameters['everyStepAgain'] = true;
        }
        $waiting = $this->waitingRow($parameters);
        if ($waiting !== null) {
            return ["The deferred steps of {$migration} are already scheduled: the scheduler's next tick runs them in the background (scheduled job {$waiting->public_id}). mh db status shows how they went."];
        }
        $write = fn (): ScheduledJob|Refusal => $this->connections->connection()->transaction(fn (): ScheduledJob|Refusal => $this->jobs->schedule(
            RunDeferredSteps::key(),
            Schedule::Once,
            CarbonImmutable::instance($this->clock->now())->utc()->toDateTimeImmutable(),
            $parameters,
            ActedBy::system(),
        ));
        $current = $this->actors->current();
        $row = $current === null ? $this->actors->actingAs($this->systemActor($migration), $write) : $write();
        if ($row instanceof Refusal) {
            throw new \LogicException("The deferred steps of {$migration} could not be scheduled: {$row->devMessage}");
        }

        return ["The deferred steps of {$migration} are scheduled: the scheduler's next tick runs them in the background (scheduled job {$row->public_id}). mh db status shows how they went."];
    }

    /**
     * The one-off row of this job that already asks for the same run and has not started.
     *
     * @param  array<string, string|bool>  $parameters  The run's arguments.
     */
    private function waitingRow(array $parameters): ?ScheduledJob
    {
        ksort($parameters);
        foreach ($this->jobs->all() as $row) {
            $asked = $row->parameters;
            ksort($asked);
            if ($row->job === RunDeferredSteps::key() && $row->schedule === Schedule::Once && $asked === $parameters) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether a migration's file is in the folder every process reads.
     *
     * @param  string  $migration  The migration.
     */
    private function inEveryProcess(string $migration): bool
    {
        $path = $this->catalogue->files()[$migration] ?? null;
        $folder = $path === null ? false : realpath(dirname($path));

        return $folder !== false && $folder === realpath($this->everyProcessFolder);
    }

    /**
     * The system scheduling a migration's steps for itself.
     *
     * @param  string  $migration  The migration.
     */
    private function systemActor(string $migration): Actor
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);

        return new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: is_string($requestId) ? $requestId : null,
            cause: 'deferredSteps:'.$migration,
        );
    }
}
