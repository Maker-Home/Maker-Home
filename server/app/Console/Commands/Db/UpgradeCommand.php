<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\RecordedSteps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db upgrade`: apply the pending migrations with Laravel's `migrate`, then schedule the deferred
 * steps of each one that has them (docs/design.md OPS-11).
 *
 * One upgrade runs at a time: a second waits for the first to finish and then finds nothing pending. A
 * migration that fails stops the upgrade at the last one that applied. Deferred steps that fail or are
 * refused do not fail the upgrade: they show as failed in `mh db status` and run again with
 * `mh db redefer`.
 */
#[Signature('mh:db:upgrade
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Apply pending migrations, then record and schedule their deferred steps')]
final class UpgradeCommand extends DatabaseCommand
{
    /**
     * Apply and schedule.
     *
     * @param  NamedLock  $locks  The upgrade lock.
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  RecordedSteps  $recorded  What `migrate` recorded.
     * @param  DeferredStepScheduler  $scheduler  Schedules the steps.
     */
    public function handle(NamedLock $locks, MigrationCatalogue $catalogue, RecordedSteps $recorded, DeferredStepScheduler $scheduler): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }

        return $this->holdingUpgradeLock($locks, function () use ($recorded, $scheduler): int {
            $recorded->take();
            if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
                $this->error('The upgrade stopped at the last migration that applied.');

                return self::FAILURE;
            }
            foreach ($recorded->take() as $migration) {
                $this->printLines($scheduler->schedule($migration));
            }

            return self::SUCCESS;
        });
    }
}
