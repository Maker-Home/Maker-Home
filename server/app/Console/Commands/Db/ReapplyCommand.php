<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\RecordedSteps;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\Migrations\Migrator;

/**
 * `mh db reapply [name]`: run one applied migration's `up()` again, then schedule its deferred steps
 * again. For development only, and refused in production.
 *
 * Nothing makes `up()` safe to run twice, so this usually needs the migration's changes taken out by
 * hand first. When `up()` fails, the migration is put back in Laravel's record as it was.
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
     * @param  Migrator  $migrator  Laravel's record of applied migrations.
     * @param  RecordedSteps  $recorded  What the run recorded.
     * @param  DeferredStepScheduler  $scheduler  Schedules the steps.
     */
    public function handle(
        RuntimeEnvironment $environment,
        NamedLock $locks,
        MigrationCatalogue $catalogue,
        Migrator $migrator,
        RecordedSteps $recorded,
        DeferredStepScheduler $scheduler,
    ): int {
        if ($this->refusedInProduction($environment) || ! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $files = $catalogue->files();
        $applied = array_values(array_filter($catalogue->applied(), static fn (string $name): bool => array_key_exists($name, $files)));
        $migration = $this->chooseMigration($catalogue, $this->argument('name'), $applied, 'Run which migration again?');
        if ($migration === null) {
            return self::FAILURE;
        }

        return $this->holdingUpgradeLock($locks, function () use ($migration, $files, $migrator, $recorded, $scheduler): int {
            $repository = $migrator->getRepository();
            $batch = $repository->getMigrationBatches()[$migration] ?? 1;
            $repository->delete((object) ['migration' => $migration]);
            $recorded->take();
            $this->line("Running {$migration} again.");
            $failure = null;
            try {
                $exitCode = $this->call('migrate', ['--force' => true, '--path' => [$files[$migration]], '--realpath' => true]);
            } catch (\Throwable $thrown) {
                $exitCode = self::FAILURE;
                $failure = $thrown->getMessage();
            }
            if ($exitCode !== self::SUCCESS) {
                $repository->log($migration, $batch);
                $this->error("{$migration} failed again and is recorded as applied, as it was.".($failure === null ? '' : ' '.$failure));

                return self::FAILURE;
            }
            foreach ($recorded->take() as $withSteps) {
                $this->printLines($scheduler->schedule($withSteps));
            }

            return self::SUCCESS;
        });
    }
}
