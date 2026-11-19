<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\MigrationRecord;
use App\Services\Database\RecordedSteps;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db reapply [name]`: run one applied migration's `up()` again, then schedule its deferred steps
 * again. For development only, and refused in production.
 *
 * Nothing makes `up()` safe to run twice, so this usually needs the migration's changes taken out by
 * hand first. A migration that runs again is recorded with the moment of that run. When `up()` fails,
 * the migration is put back in Laravel's record as it was, with the moment it had.
 */
#[Signature('mh:db:reapply
    {name? : The migration, or enough of its name to pick it out}
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Run one migration again. For development only')]
final class ReapplyCommand extends DatabaseCommand
{
    /**
     * Run it again.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  NamedLock  $locks  The upgrade lock.
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  MigrationRecord  $record  Laravel's record of applied migrations.
     * @param  RecordedSteps  $recorded  What the run recorded.
     * @param  DeferredStepScheduler  $scheduler  Schedules the steps.
     * @param  MigrationWindow  $migrations  Lets the migration's statements through.
     */
    public function handle(
        RuntimeEnvironment $environment,
        NamedLock $locks,
        MigrationCatalogue $catalogue,
        MigrationRecord $record,
        RecordedSteps $recorded,
        DeferredStepScheduler $scheduler,
        MigrationWindow $migrations,
    ): int {
        if ($this->refusedInProduction($environment) || ! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $files = $catalogue->files();
        $applied = array_values(array_filter($catalogue->applied(), static fn (string $name): bool => array_key_exists($name, $files)));
        $migration = $this->chooseMigration($catalogue, self::text($this->argument('name')), $applied, 'Run which migration again?');
        if ($migration === null) {
            return self::FAILURE;
        }

        return $this->holdingUpgradeLock($locks, function () use ($migration, $files, $record, $recorded, $scheduler, $migrations): int {
            $batch = $record->getMigrationBatches()[$migration] ?? 1;
            $at = $record->momentOf($migration);
            $record->delete((object) ['migration' => $migration]);
            $recorded->take();
            $this->line("Running {$migration} again.");
            $failure = $this->migrate($migrations, ['--path' => [$files[$migration]], '--realpath' => true]);
            if ($failure !== null) {
                $record->logAt($migration, $batch, $at);
                $this->error("{$migration} failed again and is recorded as applied, as it was. {$failure}");

                return self::FAILURE;
            }
            foreach ($recorded->take() as $withSteps) {
                $this->printLines($scheduler->schedule($withSteps));
            }

            return self::SUCCESS;
        });
    }
}
