<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\NamedLock;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\RecordedSteps;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * `mh db install`: a fresh install into an existing, empty database: every migration, then every
 * deferred step at once, in this process.
 *
 * A database that already has tables is refused, so an install never lands on data; that one is
 * upgraded instead. A migration that fails stops the install; the deferred steps of the ones that applied
 * before it are still run, and the install fails with what went wrong. The disk guard does not apply here: an empty database has nothing to protect, and a
 * new server may not have the probe yet. Then the pair that signs people's tokens is made, where none is
 * in place. `--load-samples` then loads the sample data the fixtures build ({@see LoadSamplesCommand}),
 * and is refused in production.
 */
#[Signature('mh:db:install
    {--load-samples : Also load the sample data, for development}
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Fresh install into an existing database')]
final class InstallCommand extends DatabaseCommand
{
    /**
     * Install.
     *
     * @param  NamedLock  $locks  The upgrade lock.
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  RecordedSteps  $recorded  What `migrate` recorded.
     * @param  DeferredStepRunner  $runner  Runs the steps.
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  MigrationWindow  $migrations  Lets the migrations' statements through.
     */
    public function handle(
        NamedLock $locks,
        MigrationCatalogue $catalogue,
        RecordedSteps $recorded,
        DeferredStepRunner $runner,
        RuntimeEnvironment $environment,
        ConnectionResolverInterface $connections,
        MigrationWindow $migrations,
    ): int {
        $loadSamples = $this->option('load-samples') === true;
        if ($loadSamples && $environment->isProduction()) {
            $this->error('Sample data is for development and is refused in production; nothing was done.');

            return self::FAILURE;
        }
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $connection = $connections->connection();
        $tables = $connection->selectOne('SELECT count(*) AS tables FROM pg_tables WHERE schemaname = current_schema()');
        $count = is_object($tables) ? (int) ($tables->tables ?? 0) : 0;
        if ($count > 0) {
            $this->error("The database {$connection->getDatabaseName()} already has {$count} tables, so nothing was installed. Use mh db upgrade to bring it up to date.");

            return self::FAILURE;
        }

        return $this->holdingUpgradeLock($locks, function () use ($catalogue, $recorded, $runner, $loadSamples, $migrations): int {
            $recorded->take();
            $this->line('Installing into an empty database.');
            $failure = $this->migrate($migrations);
            $applied = $catalogue->applied();
            $failed = false;
            foreach ($recorded->take() as $migration) {
                if (! in_array($migration, $applied, true)) {
                    continue;
                }
                $this->line("Running the deferred steps of {$migration} (a fresh install: the disk guard does not apply).");
                $run = $runner->run($migration, true);
                $this->printLines($run->lines);
                $failed = $failed || ! $run->outcome->isSuccess();
            }
            if ($failure !== null) {
                $this->error("The install stopped at the last migration that applied: {$failure}");

                return self::FAILURE;
            }
            if ($failed) {
                $this->error('A deferred step failed, so the install is not complete: mh db status shows which.');

                return self::FAILURE;
            }
            // The pair that signs people's tokens (API-15): made where none is in place, never printed.
            if ($this->call('mh:signIn:make-signing-key') !== self::SUCCESS) {
                $this->error('The token signing key pair was not made, so the install is not complete.');

                return self::FAILURE;
            }
            if ($loadSamples && $this->call('mh:db:load-samples') !== self::SUCCESS) {
                $this->error('The sample data was not loaded, so the install is not complete.');

                return self::FAILURE;
            }
            $this->info('Install complete.');

            return self::SUCCESS;
        });
    }
}
