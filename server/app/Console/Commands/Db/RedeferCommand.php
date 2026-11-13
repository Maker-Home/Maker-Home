<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\DeferredStepScheduler;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\MigrationCatalogue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db redefer [name]`: schedule a migration's deferred steps again, every one of them and then its
 * cleanup, with the disk guard in force. For steps that failed or were refused, once the cause is
 * fixed. Each step is safe to run again, so steps that had succeeded run again too.
 */
#[Signature('mh:db:redefer
    {name? : The migration, or enough of its name to pick it out}
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Schedule a migration\'s deferred steps again')]
final class RedeferCommand extends DatabaseCommand
{
    /**
     * Schedule again.
     *
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  DeferredStepStore  $store  The deferred steps.
     * @param  DeferredStepScheduler  $scheduler  Schedules them.
     */
    public function handle(MigrationCatalogue $catalogue, DeferredStepStore $store, DeferredStepScheduler $scheduler): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $migration = $this->chooseMigration($catalogue, $this->argument('name'), $store->migrations(), 'Schedule the deferred steps of which migration again?');
        if ($migration === null) {
            return self::FAILURE;
        }
        $store->resetToWaiting($migration);
        $this->line("Scheduling the deferred steps of {$migration} again.");
        $this->printLines($scheduler->schedule($migration));

        return self::SUCCESS;
    }
}
