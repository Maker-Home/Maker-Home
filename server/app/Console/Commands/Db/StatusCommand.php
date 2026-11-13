<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\NamedLock;
use App\Enums\DeferredStepKind;
use App\Enums\DeferredStepState;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationCatalogue;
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
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  DeferredStepStore  $store  The deferred steps.
     * @param  NamedLock  $locks  Whether a migration's steps are being run.
     * @param  DiskGuard  $guard  The free disk.
     */
    public function handle(MigrationCatalogue $catalogue, DeferredStepStore $store, NamedLock $locks, DiskGuard $guard): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $applied = $catalogue->applied();
        $pending = $catalogue->pending();
        $files = $catalogue->files();
        $this->line(count($applied).' migrations applied, '.count($pending).' pending.');
        $rows = [];
        foreach ($applied as $migration) {
            $rows[] = [$migration, array_key_exists($migration, $files) ? 'applied' : 'applied, no file here'];
        }
        foreach ($pending as $migration) {
            $rows[] = [$migration, 'pending'];
        }
        if ($rows !== []) {
            $this->table(['Migration', 'State'], $rows);
        }

        $withSteps = $store->migrations();
        $this->newLine();
        $this->line($withSteps === [] ? 'No migration has deferred steps.' : count($withSteps).' migrations have deferred steps.');
        foreach ($withSteps as $migration) {
            $running = $locks->isHeld(DeferredStepRunner::lockName($migration));
            $stepRows = [];
            foreach ($store->rows($migration) as $row) {
                $state = $row->state->value;
                if ($row->state === DeferredStepState::Running && ! $running) {
                    $state = 'interrupted';
                }
                $stepRows[] = [
                    $row->kind === DeferredStepKind::Cleanup ? 'cleanup' : (string) $row->position,
                    $row->description,
                    $state,
                    (string) $row->attempts,
                    $row->startedAt ?? '',
                    $row->endedAt ?? '',
                    $row->error ?? '',
                ];
            }
            $this->newLine();
            $this->line($migration.($running ? ' (running now)' : ''));
            $this->table(['Step', 'What it does', 'State', 'Attempts', 'Started', 'Ended', 'Error'], $stepRows);
        }
        $this->newLine();
        $this->line($guard->describe());

        return self::SUCCESS;
    }
}
