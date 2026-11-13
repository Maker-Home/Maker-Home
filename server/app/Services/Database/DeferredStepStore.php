<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DeferredStepKind;
use App\Enums\DeferredStepState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Database\DeferredStep;
use App\Support\Database\DeferredStepRow;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The working store of `migration_steps`: a row for each deferred step of each migration that has them,
 * and one for its cleanup, with its state, attempts, last error, start and end.
 *
 * It is working state, kept so the steps can be run and shown, not a record: it is written here and
 * nowhere else, through the query builder on the default connection. Recording happens inside the
 * migration's own transaction, so a migration and its steps' rows are made together; every other write
 * is one statement in autocommit, since the steps themselves run outside any transaction. A database not
 * yet installed has no table, and is read as having no steps.
 */
final readonly class DeferredStepStore
{
    /** The table. */
    public const string TABLE = 'migration_steps';

    /**
     * @param  ConnectionResolverInterface  $connections  The database's connections.
     * @param  ClockInterface  $clock  The time each change is stamped with.
     * @param  WorkingStore  $workingStore  The one way a working table is written.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private WorkingStore $workingStore,
    ) {}

    /**
     * Record a migration's steps and its cleanup as waiting, in place of any rows it had.
     *
     * @param  string  $migration  The migration's name.
     * @param  list<DeferredStep>  $steps  Its steps, in order.
     */
    public function record(string $migration, array $steps): void
    {
        $now = $this->now();
        $rows = [];
        foreach ($steps as $index => $step) {
            $rows[] = $this->newRow($migration, DeferredStepKind::Step, $index + 1, $step->description, $now);
        }
        $rows[] = $this->newRow($migration, DeferredStepKind::Cleanup, 0, 'Cleanup, once every step has succeeded', $now);
        $this->write(function () use ($migration, $rows): void {
            $connection = $this->connection();
            $connection->table(self::TABLE)->where('migration', $migration)->delete();
            $connection->table(self::TABLE)->insert($rows);
        });
    }

    /**
     * A migration's rows: its steps in order, then its cleanup.
     *
     * @param  string  $migration  The migration's name.
     * @return list<DeferredStepRow>
     */
    public function rows(string $migration): array
    {
        if (! $this->recordExists()) {
            return [];
        }
        $found = $this->connection()->table(self::TABLE)->where('migration', $migration)
            ->orderByRaw('CASE WHEN kind = ? THEN 1 ELSE 0 END', [DeferredStepKind::Cleanup->value])
            ->orderBy('position')
            ->get();
        $rows = [];
        foreach ($found as $row) {
            /** @var object{migration: string, kind: string, position: int, description: string, state: string, attempts: int, error: ?string, started_at: ?string, ended_at: ?string} $row */
            $rows[] = new DeferredStepRow(
                $row->migration,
                DeferredStepKind::from($row->kind),
                (int) $row->position,
                $row->description,
                DeferredStepState::from($row->state),
                (int) $row->attempts,
                $row->error,
                $row->started_at,
                $row->ended_at,
            );
        }

        return $rows;
    }

    /**
     * The names of every migration that has rows, in name order, which is the order they applied in.
     *
     * @return list<string>
     */
    public function migrations(): array
    {
        if (! $this->recordExists()) {
            return [];
        }
        /** @var list<string> $names */
        $names = $this->connection()->table(self::TABLE)->distinct()->orderBy('migration')->pluck('migration')->all();

        return $names;
    }

    /**
     * Set every row of a migration back to waiting, to run every step and the cleanup again.
     *
     * @param  string  $migration  The migration's name.
     */
    public function resetToWaiting(string $migration): void
    {
        $this->write(function () use ($migration): void {
            $this->connection()->table(self::TABLE)->where('migration', $migration)
                ->update(['state' => DeferredStepState::Waiting->value, 'error' => null, 'updated_at' => $this->now()]);
        });
    }

    /**
     * Mark one row started: running, one more attempt, no error, no end.
     *
     * @param  string  $migration  The migration's name.
     * @param  DeferredStepKind  $kind  A step or the cleanup.
     * @param  int  $position  The step's position, 0 for the cleanup.
     */
    public function markRunning(string $migration, DeferredStepKind $kind, int $position): void
    {
        $now = $this->now();
        $this->write(function () use ($migration, $kind, $position, $now): void {
            $this->connection()->table(self::TABLE)
                ->where(['migration' => $migration, 'kind' => $kind->value, 'position' => $position])
                ->update([
                    'state' => DeferredStepState::Running->value,
                    'attempts' => $this->connection()->raw('attempts + 1'),
                    'error' => null,
                    'started_at' => $now,
                    'ended_at' => null,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Mark one row finished, with its error when it failed.
     *
     * @param  string  $migration  The migration's name.
     * @param  DeferredStepKind  $kind  A step or the cleanup.
     * @param  int  $position  The step's position, 0 for the cleanup.
     * @param  ?string  $error  The failure, or null when it succeeded.
     */
    public function markEnded(string $migration, DeferredStepKind $kind, int $position, ?string $error): void
    {
        $now = $this->now();
        $this->write(function () use ($migration, $kind, $position, $now, $error): void {
            $this->connection()->table(self::TABLE)
                ->where(['migration' => $migration, 'kind' => $kind->value, 'position' => $position])
                ->update([
                    'state' => ($error === null ? DeferredStepState::Succeeded : DeferredStepState::Failed)->value,
                    'error' => $error,
                    'ended_at' => $now,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Show every step of a migration not yet succeeded as failed, with the disk guard's reason. The
     * cleanup is left waiting: it never started.
     *
     * @param  string  $migration  The migration's name.
     * @param  string  $reason  Why the run was refused.
     */
    public function markRefused(string $migration, string $reason): void
    {
        $now = $this->now();
        $this->write(function () use ($migration, $now, $reason): void {
            $this->connection()->table(self::TABLE)
                ->where(['migration' => $migration, 'kind' => DeferredStepKind::Step->value])
                ->where('state', '<>', DeferredStepState::Succeeded->value)
                ->update(['state' => DeferredStepState::Failed->value, 'error' => $reason, 'ended_at' => $now, 'updated_at' => $now]);
        });
    }

    /**
     * A new row, waiting.
     *
     * @param  string  $migration  The migration's name.
     * @param  DeferredStepKind  $kind  A step or the cleanup.
     * @param  int  $position  The step's position, 0 for the cleanup.
     * @param  string  $description  What it does.
     * @param  string  $now  The moment, as written.
     * @return array<string, string|int|null>
     */
    private function newRow(string $migration, DeferredStepKind $kind, int $position, string $description, string $now): array
    {
        return [
            'migration' => $migration,
            'kind' => $kind->value,
            'position' => $position,
            'description' => $description,
            'state' => DeferredStepState::Waiting->value,
            'attempts' => 0,
            'error' => null,
            'started_at' => null,
            'ended_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * The moment now, as a `timestamptz` takes it.
     */
    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    /**
     * Write `migration_steps` through the working store, the one way a working table is written.
     *
     * @param  \Closure(): void  $work  The writing.
     */
    private function write(\Closure $work): void
    {
        $this->workingStore->write(WorkingTable::MigrationSteps, static function () use ($work): void {
            $work();
        });
    }

    /**
     * Whether the table is there: a database not yet installed has none, and is read as having no steps.
     */
    private function recordExists(): bool
    {
        $found = $this->connection()->selectOne('SELECT to_regclass(?) IS NOT NULL AS present', [self::TABLE]);

        return is_object($found) && ($found->present ?? false) === true;
    }

    /**
     * The default connection.
     */
    private function connection(): ConnectionInterface
    {
        return $this->connections->connection();
    }
}
