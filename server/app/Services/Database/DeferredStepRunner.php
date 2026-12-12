<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\NamedLock;
use App\Enums\DeferredRunOutcome;
use App\Enums\DeferredStepState;
use App\Enums\DeferredStepType;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Support\Database\DatabaseFailure;
use App\Support\Database\DeferredRun;
use App\Support\Database\DeferredStep;
use App\Support\Database\DeferredStepRow;
use App\Support\System\AlertHandler;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the deferred steps of one migration that are not yet done, in order, then its cleanup
 * (docs/design.md OPS-11, D162). The one place they run: the scheduled job, the command line and a
 * fresh install all come here.
 *
 * - One process at a time per migration: the run holds the session lock `database.deferredSteps:<name>`
 *   for its whole length and does nothing when another process holds it. The lock lives in the
 *   connection's session, so while it is held the connection does not reconnect: a lost session fails
 *   the statement in flight and ends the run, leaving its step recorded as running, which status shows
 *   as interrupted, rather than going on unlocked in a new session.
 * - Every step runs outside any transaction, so its chunks' locks are released as each finishes; a run
 *   started inside a transaction is a bug and throws, and a step that leaves a transaction open fails.
 * - The disk guard comes first ({@see DiskGuard}). A refusal runs nothing and shows every step not yet
 *   done as failed, with the reason; they run again once there is room. Only `mh db run-deferred` and a
 *   fresh install waive it.
 * - A step that succeeded is not run again by this run. A failure stops the run there; the steps after
 *   it stay as they were. `mh db redefer` and `mh db run-deferred` ask for every step again: the rows are
 *   set back to waiting under the lock, as the run's first act, so a run that finds the lock taken
 *   changes nothing, and every step runs again, which each is safe to.
 * - The cleanup runs only once every step has succeeded. Its error is recorded and logged and halts
 *   nothing.
 *
 * Each step's state, attempts, error, start and end are kept in `migration_steps` ({@see DeferredStepStore});
 * a failure is kept as {@see DatabaseFailure} describes it, so no row value reaches the record or the log.
 */
final readonly class DeferredStepRunner
{
    /** The lock a migration's run holds, before the migration's name. */
    public const string LOCK_PREFIX = 'database.deferredSteps:';

    /**
     * @param  MigrationCatalogue  $catalogue  Finds the migration's file and makes its object.
     * @param  DeferredStepStore  $store  The record of each step.
     * @param  DiskGuard  $guard  The disk guard.
     * @param  NamedLock  $locks  The migration's lock.
     * @param  ConnectionResolverInterface  $connections  The connection the steps run on.
     * @param  LoggerInterface  $log  The log.
     * @param  MigrationWindow  $migrations  Lets a step's own work write as its migration could.
     */
    public function __construct(
        private MigrationCatalogue $catalogue,
        private DeferredStepStore $store,
        private DiskGuard $guard,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
        private MigrationWindow $migrations,
    ) {}

    /**
     * The name of the lock a migration's run holds.
     *
     * @param  string  $migration  The migration's name.
     */
    public static function lockName(string $migration): string
    {
        return self::LOCK_PREFIX.$migration;
    }

    /**
     * Run what is not yet done of one migration's deferred steps, then its cleanup.
     *
     * @param  string  $migration  The migration's name.
     * @param  bool  $waiveDiskGuard  Run whatever the disk guard says: for a person who has chosen the
     *                                moment, and for a fresh install, which has nothing to protect.
     * @param  bool  $everyStepAgain  Run every step and the cleanup again, those that had succeeded too.
     * @param  ?\Closure(string): void  $onLine  Told each line as it happens, for a terminal.
     *
     * @throws \LogicException When called inside a transaction.
     */
    public function run(string $migration, bool $waiveDiskGuard, bool $everyStepAgain = false, ?\Closure $onLine = null): DeferredRun
    {
        $lines = [];
        $say = static function (string $line) use (&$lines, $onLine): void {
            $lines[] = $line;
            if ($onLine !== null) {
                $onLine($line);
            }
        };
        $connection = $this->connections->connection();
        if ($connection->transactionLevel() > 0) {
            throw new \LogicException("The deferred steps of {$migration} run outside any transaction; one is open.");
        }
        $definition = $this->catalogue->deferred($migration);
        if ($definition === null) {
            $say("No migration {$migration} with deferred steps was found.");

            return new DeferredRun($migration, DeferredRunOutcome::Unknown, $lines);
        }
        if (! $this->locks->acquireForSession(self::lockName($migration), 0)) {
            $say("Another process is running the deferred steps of {$migration}; nothing was run.");

            return new DeferredRun($migration, DeferredRunOutcome::Busy, $lines);
        }
        $held = fn (): DeferredRunOutcome => $this->runHeld($migration, $definition->deferredSteps(), $definition->cleanup(...), $waiveDiskGuard, $everyStepAgain, $say);
        try {
            $outcome = $connection instanceof AuditedConnection ? $connection->withoutReconnecting($held) : $held();
        } finally {
            $this->release($migration);
        }

        return new DeferredRun($migration, $outcome, $lines);
    }

    /**
     * Release a migration's lock. When the session that held it was lost, the lock went with it and the
     * release has nothing to do, so a failure here is not the run's failure.
     *
     * @param  string  $migration  The migration's name.
     */
    private function release(string $migration): void
    {
        try {
            $this->locks->releaseForSession(self::lockName($migration));
        } catch (\Throwable $failure) {
            $this->log->warning('The lock of a deferred run could not be released; its session is gone', ['migration' => $migration, 'error' => DatabaseFailure::describe($failure)]);
        }
    }

    /**
     * The run, with the migration's lock held.
     *
     * @param  string  $migration  The migration's name.
     * @param  list<DeferredStep>  $steps  Its steps, as its file lists them now.
     * @param  \Closure(): void  $cleanup  Its cleanup.
     * @param  bool  $waiveDiskGuard  Whether the disk guard is waived.
     * @param  bool  $everyStepAgain  Whether every row is set back to waiting first.
     * @param  \Closure(string): void  $say  Where each line goes.
     */
    private function runHeld(string $migration, array $steps, \Closure $cleanup, bool $waiveDiskGuard, bool $everyStepAgain, \Closure $say): DeferredRunOutcome
    {
        if ($everyStepAgain) {
            $this->store->resetToWaiting($migration);
        }
        $rows = $this->store->rows($migration);
        if ($rows === []) {
            $this->store->record($migration, $steps);
            $rows = $this->store->rows($migration);
        }
        $stepRows = array_values(array_filter($rows, static fn (DeferredStepRow $row): bool => $row->type === DeferredStepType::Step));
        if (count($stepRows) !== count($steps)) {
            $say("The migration {$migration} lists ".count($steps).' deferred steps and '.count($stepRows).' were recorded: an applied migration was changed. Nothing was run.');
            $this->log->error('Deferred steps not run: the migration differs from what was recorded', ['migration' => $migration, AlertHandler::ABOUT => 'migration '.$migration]);

            return DeferredRunOutcome::Failed;
        }
        $toRun = [];
        foreach ($stepRows as $index => $row) {
            if ($row->state !== DeferredStepState::Succeeded) {
                $toRun[$row->position] = $steps[$index];
            }
        }
        $cleanupRow = array_values(array_filter($rows, static fn (DeferredStepRow $row): bool => $row->type === DeferredStepType::Cleanup))[0] ?? null;
        $cleanupDone = $cleanupRow !== null && $cleanupRow->state === DeferredStepState::Succeeded;
        if ($toRun === [] && $cleanupDone) {
            $say("Every deferred step of {$migration} and its cleanup had succeeded; nothing to run.");

            return DeferredRunOutcome::NothingToRun;
        }

        if ($toRun !== []) {
            $check = $this->guard->check($steps, $migration);
            if (! $check->allowed && ! $waiveDiskGuard) {
                $this->store->markRefused($migration, $check->reason);
                $say($check->reason.' Its steps show as failed; mh db redefer runs them again once there is room.');
                $this->log->warning('Deferred steps refused by the disk guard', ['migration' => $migration, 'reason' => $check->reason]);

                return DeferredRunOutcome::Refused;
            }
            if ($waiveDiskGuard) {
                $say('Disk guard waived. '.$check->reason);
                $this->log->warning('Deferred steps run with the disk guard waived', ['migration' => $migration, 'measured' => $check->reason]);
            } else {
                $say('Disk guard: '.$check->reason);
            }
        }

        foreach ($toRun as $position => $step) {
            $failure = $this->attempt($migration, DeferredStepType::Step, $position, $step->perform(...));
            if ($failure !== null) {
                $say("Step {$position} of {$migration} ({$step->description}) failed: {$failure}");
                $this->log->error('A deferred step failed', ['migration' => $migration, 'position' => $position, 'error' => $failure, AlertHandler::ABOUT => 'migration '.$migration]);

                return DeferredRunOutcome::Failed;
            }
            $say("Step {$position} of {$migration} ({$step->description}) succeeded.");
            $this->log->info('A deferred step succeeded', ['migration' => $migration, 'position' => $position]);
        }

        $failure = $this->attempt($migration, DeferredStepType::Cleanup, 0, static function (ConnectionInterface $unused) use ($cleanup): void {
            $cleanup();
        });
        if ($failure !== null) {
            $say("The cleanup of {$migration} failed, and is run again with the steps: {$failure}");
            $this->log->error('A migration cleanup failed', ['migration' => $migration, 'error' => $failure, AlertHandler::ABOUT => 'migration '.$migration]);
        } else {
            $say("The cleanup of {$migration} succeeded.");
        }

        return DeferredRunOutcome::Finished;
    }

    /**
     * Run one row's work outside any transaction and record how it went.
     *
     * @param  string  $migration  The migration's name.
     * @param  DeferredStepType  $type  A step or the cleanup.
     * @param  int  $position  The step's position, 0 for the cleanup.
     * @param  \Closure(ConnectionInterface): mixed  $work  The work, given the connection.
     * @return ?string The failure, or null when it succeeded.
     */
    private function attempt(string $migration, DeferredStepType $type, int $position, \Closure $work): ?string
    {
        $connection = $this->connections->connection();
        $this->store->markRunning($migration, $type, $position);
        $failure = null;
        try {
            // A step is its migration's own work, so the write guard lets it write what a migration may.
            $this->migrations->during(static fn (): mixed => $work($connection));
        } catch (\Throwable $thrown) {
            $failure = DatabaseFailure::describe($thrown);
        }
        if ($connection->transactionLevel() > 0) {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $failure ??= 'it left a transaction open, which was rolled back: a deferred step never holds one across its chunks.';
        }
        $this->store->markEnded($migration, $type, $position, $failure);

        return $failure;
    }
}
