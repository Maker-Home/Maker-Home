<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Enums\DeferredStepState;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\MigrationCatalogue;
use App\Services\Scheduling\ScheduledDeferredSteps;
use App\Support\Database\DeferredStepRow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db upgrade`: apply the pending migrations with Laravel's `migrate`, then schedule the deferred
 * steps of each one that has them (docs/design.md OPS-11).
 *
 * Which steps to schedule is read from the stored rows, never from what this process applied: every
 * applied migration whose steps are all still waiting and never started is scheduled, whichever process
 * applied it. So an upgrade killed after a migration applied and before its steps were scheduled (a kill,
 * or a fatal error in a later migration) leaves steps the next upgrade schedules, though it finds nothing
 * pending; a migration whose steps already wait on a scheduled job is not given a second one
 * ({@see ScheduledDeferredSteps}).
 *
 * One upgrade runs at a time: a second waits for the first to finish and then finds nothing pending. A
 * migration that fails stops the upgrade at the last one that applied; the deferred steps of the ones
 * that applied before it are still scheduled, since nothing else would schedule them, and then the
 * upgrade fails with what went wrong. Deferred steps that fail or are refused do not fail the upgrade:
 * they show as failed in `mh db status` and run again with `mh db redefer`.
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
     * @param  DeferredStepStore  $steps  The stored steps of every migration.
     * @param  DeferredStepScheduler  $scheduler  Schedules the steps.
     * @param  MigrationWindow  $migrations  Lets the migrations' statements through.
     */
    public function handle(NamedLock $locks, MigrationCatalogue $catalogue, DeferredStepStore $steps, DeferredStepScheduler $scheduler, MigrationWindow $migrations): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }

        return $this->holdingUpgradeLock($locks, function () use ($catalogue, $steps, $scheduler, $migrations): int {
            $failure = $this->migrate($migrations);
            $applied = $catalogue->applied();
            $files = $catalogue->files();
            foreach ($steps->migrations() as $migration) {
                if (isset($files[$migration]) && in_array($migration, $applied, true) && self::neverStarted($steps->rows($migration))) {
                    $this->printLines($scheduler->schedule($migration));
                }
            }
            if ($failure !== null) {
                $this->error("The upgrade stopped at the last migration that applied: {$failure}");

                return self::FAILURE;
            }

            return self::SUCCESS;
        });
    }

    /**
     * Whether a migration's steps and cleanup are all still waiting and none was ever started: steps that
     * ran, failed or were refused are shown by `mh db status` and run again only when a person asks.
     *
     * @param  list<DeferredStepRow>  $rows  The migration's rows.
     */
    private static function neverStarted(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row->state !== DeferredStepState::Waiting || $row->attempts !== 0) {
                return false;
            }
        }

        return $rows !== [];
    }
}
