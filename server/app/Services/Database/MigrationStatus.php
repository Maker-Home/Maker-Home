<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\NamedLock;
use App\Enums\DeferredStepState;
use App\Enums\MigrationState;
use App\Enums\MigrationStepsState;
use App\Enums\MigrationStepState;
use App\Support\Database\DeferredStepRow;
use App\Support\Database\MigrationEntry;
use App\Support\Database\MigrationPage;
use App\Support\Database\MigrationStepsStatus;
use App\Support\Database\MigrationStepStatus;

/**
 * Where the database's migrations stand (docs/design.md OPS-11, ADM-17): which have applied, in which
 * upgrade and when, where that was recorded, which the code holds and wait, whether the code still holds each one's file, and how each
 * one's deferred steps stand. `mh db status`, `readSystemStatus` and `listMigrations` read through it, so
 * they show the same.
 *
 * It alone decides how a step is shown and how a migration's steps stand as a whole. A step recorded as
 * running whose migration's lock no process holds was interrupted. A migration's steps have failed where
 * one failed or was interrupted, else are running where a process holds its lock, else are waiting where
 * one waits, else have succeeded. The lock is asked only of a migration whose steps have not all
 * succeeded, so the steps of any number of migrations are read in a fixed number of statements and one
 * question of the lock for each of those. A page asks it of the migrations on the page; under a filter on
 * how the steps stand, of each migration the filter is tried on, since how its steps stand cannot be told
 * without it. It reads and never writes.
 */
final readonly class MigrationStatus
{
    /**
     * @param  MigrationCatalogue  $catalogue  The migrations' files.
     * @param  MigrationRecord  $record  Laravel's record of the migrations applied, with the number of the
     *                                   upgrade, its batch, that applied each, and when each applied.
     * @param  DeferredStepStore  $store  The deferred steps.
     * @param  NamedLock  $locks  Whether a process is running a migration's steps.
     */
    public function __construct(
        private MigrationCatalogue $catalogue,
        private MigrationRecord $record,
        private DeferredStepStore $store,
        private NamedLock $locks,
    ) {}

    /**
     * The migrations applied, in the order they applied, each with the number of its upgrade.
     *
     * @return array<string, int> The upgrade's number, by migration's name; empty on a database not yet installed.
     */
    public function applied(): array
    {
        if (! $this->record->repositoryExists()) {
            return [];
        }
        $applied = [];
        foreach ($this->record->getMigrationBatches() as $name => $batch) {
            $applied[(string) $name] = (int) $batch;
        }

        return $applied;
    }

    /**
     * When each migration applied, for those whose moment was recorded: none applied before the record
     * kept moments has one.
     *
     * @return array<string, string> The moment as the database wrote it, in UTC, by migration's name.
     */
    public function appliedAt(): array
    {
        return $this->record->moments();
    }

    /**
     * The migrations the code holds that have not applied, in the order they would.
     *
     * @param  ?array<string, int>  $applied  What {@see applied()} answered, where the caller holds it already.
     * @return list<string>
     */
    public function waiting(?array $applied = null): array
    {
        $applied ??= $this->applied();

        return array_values(array_filter(array_keys($this->catalogue->files()), static fn (string $name): bool => ! array_key_exists($name, $applied)));
    }

    /**
     * Whether the code holds a migration's file, by its name.
     *
     * @return array<string, true> The names of the files the code holds.
     */
    public function inCode(): array
    {
        return array_fill_keys(array_keys($this->catalogue->files()), true);
    }

    /**
     * The names of the migrations that have deferred steps recorded, in name order.
     *
     * @return list<string>
     */
    public function withSteps(): array
    {
        return $this->store->migrations();
    }

    /**
     * The names of the migrations with deferred steps recorded that the list of migrations lists: those
     * applied and those the code holds. A migration with rows that is neither is left out.
     *
     * @param  array<string, int>  $applied  What {@see applied()} answered.
     * @return list<string> In name order.
     */
    public function listedWithSteps(array $applied): array
    {
        $files = $this->catalogue->files();

        return array_values(array_filter($this->store->migrations(), static fn (string $name): bool => array_key_exists($name, $applied) || array_key_exists($name, $files)));
    }

    /**
     * How the deferred steps of some migrations stand.
     *
     * @param  list<string>  $migrations  The migrations' names.
     * @param  bool  $askEveryLock  Ask the lock of every one, its steps all succeeded or not, as `mh db
     *                              status` shows each one being run now.
     * @return array<string, MigrationStepsStatus> By name, in name order; a migration with no steps is not a key.
     */
    public function steps(array $migrations, bool $askEveryLock = false): array
    {
        $status = [];
        foreach ($this->store->rowsOf($migrations) as $migration => $rows) {
            $status[$migration] = $this->stepsOf($migration, $rows, $askEveryLock);
        }

        return $status;
    }

    /**
     * One page of every migration, applied or waiting, the newest first by name, each with its steps.
     *
     * @param  ?MigrationState  $state  Only migrations in this state.
     * @param  ?MigrationStepsState  $stepsState  Only migrations whose steps stand so; one with no steps is
     *                                            then left out.
     * @param  ?string  $before  Only migrations whose names sort before this one, the last of the page before.
     * @param  int  $limit  The most on the page.
     */
    public function page(?MigrationState $state, ?MigrationStepsState $stepsState, ?string $before, int $limit): MigrationPage
    {
        $applied = $this->applied();
        $moments = $this->appliedAt();
        $files = $this->catalogue->files();
        $entries = [];
        foreach ($applied as $name => $upgrade) {
            $at = $moments[$name] ?? null;
            $entries[$name] = new MigrationEntry($name, MigrationState::Applied, $upgrade, array_key_exists($name, $files), $at === null ? null : new \DateTimeImmutable($at));
        }
        foreach (array_keys($files) as $name) {
            $entries[$name] ??= new MigrationEntry($name, MigrationState::Waiting, null, true);
        }
        krsort($entries, SORT_STRING);
        $matching = array_values(array_filter($entries, static fn (MigrationEntry $entry): bool => $state === null || $entry->state === $state));
        $ahead = static fn (MigrationEntry $entry): bool => $before === null || strcmp($entry->name, $before) < 0;
        if ($stepsState === null) {
            $candidates = array_values(array_filter($matching, $ahead));
            $page = array_slice($candidates, 0, $limit);
            $steps = $this->steps(array_map(static fn (MigrationEntry $entry): string => $entry->name, $page));

            return new MigrationPage(
                array_map(static fn (MigrationEntry $entry): MigrationEntry => $entry->withSteps($steps[$entry->name] ?? null), $page),
                count($candidates) > $limit,
                count($matching),
            );
        }
        // Kept to how their steps stand: the steps of every migration in the state are read, so the whole is counted.
        $steps = $this->steps(array_map(static fn (MigrationEntry $entry): string => $entry->name, $matching));
        $kept = [];
        foreach ($matching as $entry) {
            $own = $steps[$entry->name] ?? null;
            if ($own !== null && $own->state === $stepsState) {
                $kept[] = $entry->withSteps($own);
            }
        }
        $candidates = array_values(array_filter($kept, $ahead));

        return new MigrationPage(array_slice($candidates, 0, $limit), count($candidates) > $limit, count($kept));
    }

    /**
     * How one migration's steps stand.
     *
     * @param  string  $migration  The migration's name.
     * @param  list<DeferredStepRow>  $rows  Its rows, steps in order, then its cleanup.
     * @param  bool  $askLock  Ask the lock even where every step has succeeded.
     */
    private function stepsOf(string $migration, array $rows, bool $askLock): MigrationStepsStatus
    {
        $allSucceeded = array_all($rows, static fn (DeferredStepRow $row): bool => $row->state === DeferredStepState::Succeeded);
        $held = ($askLock || ! $allSucceeded) && $this->locks->isHeld(DeferredStepRunner::lockName($migration));
        $steps = [];
        foreach ($rows as $row) {
            $steps[] = new MigrationStepStatus($row, match ($row->state) {
                DeferredStepState::Waiting => MigrationStepState::Waiting,
                DeferredStepState::Running => $held ? MigrationStepState::Running : MigrationStepState::Interrupted,
                DeferredStepState::Succeeded => MigrationStepState::Succeeded,
                DeferredStepState::Failed => MigrationStepState::Failed,
            });
        }
        $shown = array_map(static fn (MigrationStepStatus $step): MigrationStepState => $step->state, $steps);
        $state = match (true) {
            $allSucceeded => MigrationStepsState::Succeeded,
            in_array(MigrationStepState::Failed, $shown, true), in_array(MigrationStepState::Interrupted, $shown, true) => MigrationStepsState::Failed,
            $held => MigrationStepsState::Running,
            in_array(MigrationStepState::Waiting, $shown, true) => MigrationStepsState::Waiting,
            default => MigrationStepsState::Succeeded,
        };

        return new MigrationStepsStatus($steps, $state, $held);
    }
}
