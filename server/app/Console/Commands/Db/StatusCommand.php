<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Enums\DeferredStepType;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\MigrationStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db status`: the migrations applied and pending, every deferred step and where it stands, and the
 * database host's free disk.
 *
 * A step recorded as running whose migration's lock nobody holds was interrupted, and is shown so; the
 * next run of its migration starts it again.
 */
#[Signature('mh:db:status
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Show the migrations applied and pending, and the state of every deferred step')]
final class StatusCommand extends DatabaseCommand
{
    /**
     * Show the status.
     *
     * @param  MigrationCatalogue  $catalogue  Where the folders given are registered.
     * @param  MigrationStatus  $status  Where the migrations and their steps stand.
     * @param  DiskGuard  $guard  The free disk.
     */
    public function handle(MigrationCatalogue $catalogue, MigrationStatus $status, DiskGuard $guard): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $applied = $status->applied();
        $pending = $status->waiting($applied);
        $files = $status->inCode();
        $this->line(count($applied).' migrations applied, '.count($pending).' pending.');
        $rows = [];
        foreach (array_keys($applied) as $migration) {
            $rows[] = [$migration, array_key_exists($migration, $files) ? 'applied' : 'applied, no file here'];
        }
        foreach ($pending as $migration) {
            $rows[] = [$migration, 'pending'];
        }
        if ($rows !== []) {
            $this->table(['Migration', 'State'], $rows);
        }

        $withSteps = $status->steps($status->withSteps(), true);
        $this->newLine();
        $this->line($withSteps === [] ? 'No migration has deferred steps.' : count($withSteps).' migrations have deferred steps.');
        foreach ($withSteps as $migration => $steps) {
            $stepRows = [];
            foreach ($steps->steps as $step) {
                $row = $step->row;
                $stepRows[] = [
                    $row->type === DeferredStepType::Cleanup ? 'cleanup' : (string) $row->position,
                    $row->description,
                    $step->state->value,
                    (string) $row->attempts,
                    $row->startedAt ?? '',
                    $row->endedAt ?? '',
                    $row->error ?? '',
                ];
            }
            $this->newLine();
            $this->line($migration.($steps->lockHeld ? ' (running now)' : ''));
            $this->table(['Step', 'What it does', 'State', 'Attempts', 'Started', 'Ended', 'Error'], $stepRows);
        }
        $this->newLine();
        $this->line($guard->describe());

        return self::SUCCESS;
    }
}
