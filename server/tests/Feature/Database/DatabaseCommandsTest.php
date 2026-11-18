<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Console\Commands\Db\UpgradeCommand;
use App\Contracts\DatabaseHostDisk;
use App\Contracts\NamedLock;
use App\Enums\EnvironmentName;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\RuntimeEnvironment;
use Database\Fixtures\FrontendFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The `mh db` commands' own answers, through artisan against the run's own database.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class DatabaseCommandsTest extends TestCase
{
    public function test_the_framework_tables_and_the_step_record_exist_after_migrating(): void
    {
        foreach (['cache', 'cache_locks', 'jobs', 'failed_jobs', 'sessions', 'migration_steps'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('jobs', ['queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']));
        $this->assertTrue(Schema::hasColumns('migration_steps', ['migration', 'type', 'position', 'state', 'attempts', 'error', 'started_at', 'ended_at']));
    }

    public function test_status_counts_the_migrations_and_shows_the_free_disk(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:status');

        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/\d+ migrations applied, 0 pending\./', $output);
        $this->assertStringContainsString('0001_01_01_000001_create_migration_steps_table', $output);
        $this->assertStringContainsString('The database host has', $output);
    }

    public function test_status_of_a_database_not_yet_installed_shows_nothing_applied(): void
    {
        $scratch = TestRun::current()->name.'e';
        $guard = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $guard->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            [$exitCode, $output] = $this->runCommand('mh:db:status');

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('0 migrations applied', $output);
            $this->assertStringContainsString('No migration has deferred steps.', $output);
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $guard->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_install_refuses_a_database_that_has_tables(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:install');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('already has', $output);
        $this->assertStringContainsString('mh db upgrade', $output);
    }

    #[Group('slow')]
    public function test_create_makes_a_database_and_installs_into_it(): void
    {
        $name = TestRun::current()->name.'c';
        $guard = $this->lockedServerConnection($name);
        try {
            [$exitCode, $output] = $this->runCommand('mh:db:create', ['name' => $name, '--load-samples' => true]);
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Install complete.', $output);
            $this->assertStringContainsString('Loaded the sample data.', $output);
            $this->assertSame($name, DB::connection()->getDatabaseName());
            $this->assertTrue(Schema::hasTable('jobs'));

            [$againExitCode, $againOutput] = $this->runCommand('mh:db:create', ['name' => $name]);
            $this->assertSame(1, $againExitCode);
            $this->assertStringContainsString('already exists', $againOutput);
        } finally {
            DB::disconnect();
            $guard->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        }
    }

    public function test_laravels_commands_that_roll_back_or_wipe_are_refused(): void
    {
        $applied = DB::table('migrations')->count();

        foreach (['migrate:rollback', 'migrate:reset', 'migrate:refresh', 'migrate:fresh', 'db:wipe'] as $command) {
            [$exitCode, $output] = $this->runCommand($command);
            $this->assertSame(1, $exitCode, $command);
            $this->assertStringContainsString('prohibited', $output, $command);
        }
        $this->assertSame($applied, DB::table('migrations')->count());
        $this->assertTrue(Schema::hasTable('audit_entries'));
    }

    public function test_create_refuses_a_name_that_is_not_a_plain_identifier(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:create', ['name' => 'Bad-Name']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('is not a database name', $output);
    }

    public function test_reapply_release_and_samples_are_refused_in_production(): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $this->useCopiedDatabaseFolder(false);

        [$reapplyExitCode, $reapplyOutput] = $this->runCommand('mh:db:reapply', ['name' => 'create_framework_tables']);
        [$releaseExitCode, $releaseOutput] = $this->runCommand('mh:db:release', ['--force' => true]);
        [$installExitCode, $installOutput] = $this->runCommand('mh:db:install', ['--load-samples' => true]);
        [$samplesExitCode, $samplesOutput] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(1, $reapplyExitCode);
        $this->assertStringContainsString('refused in production', $reapplyOutput);
        $this->assertSame(1, $releaseExitCode);
        $this->assertStringContainsString('refused in production', $releaseOutput);
        $this->assertSame(1, $installExitCode);
        $this->assertStringContainsString('refused in production', $installOutput);
        $this->assertSame(1, $samplesExitCode);
        $this->assertStringContainsString('refused in production', $samplesOutput);
    }

    public function test_the_samples_register_the_development_frontend_once_however_often_they_are_loaded(): void
    {
        [$firstExitCode, $firstOutput] = $this->runCommand('mh:db:load-samples');
        $clients = DB::table('oauth_clients')->count();
        [$secondExitCode, $secondOutput] = $this->runCommand('mh:db:load-samples');

        $this->assertSame([0, 0], [$firstExitCode, $secondExitCode], $firstOutput.$secondOutput);
        $this->assertStringContainsString(FrontendFixture::DEVELOPMENT_CLIENT_ID, $secondOutput);
        $this->assertSame($clients, DB::table('oauth_clients')->count());
        $this->assertSame(1, DB::table('oauth_clients')->where('public_id', FrontendFixture::DEVELOPMENT_CLIENT_ID)->count());
    }

    public function test_the_samples_say_in_one_line_when_the_site_is_reached_by_an_address_and_load_all_the_same(): void
    {
        config(['app.url' => 'https://server.localhost:8192']);
        [$localExitCode, $localOutput] = $this->runCommand('mh:db:load-samples');
        // The development client is one for the whole run, so the address it gains here is rolled back.
        DB::beginTransaction();

        try {
            config(['app.url' => 'https://192.0.2.1:8192']);
            [$addressExitCode, $addressOutput] = $this->runCommand('mh:db:load-samples');
            config(['app.development.second_address' => '192.0.2.1']);
            [$bothExitCode, $bothOutput] = $this->runCommand('mh:db:load-samples');
        } finally {
            DB::rollBack();
            config(['app.development.second_address' => null]);
        }
        config(['app.url' => 'https://127.0.0.1:8192']);
        [$loopbackExitCode, $loopbackOutput] = $this->runCommand('mh:db:load-samples');

        $this->assertSame([0, 0, 0], [$localExitCode, $addressExitCode, $loopbackExitCode], $localOutput.$addressOutput.$loopbackOutput);
        $this->assertStringNotContainsString('MH_DEV_ADDRESS', $localOutput);
        $this->assertSame(1, substr_count($addressOutput, 'The development site is reached from other machines (MH_DEV_ADDRESS is 192.0.2.1), and the sample admin\'s password is known to everyone.'));
        $this->assertStringContainsString('https://192.0.2.1:8191/signIn/return', $addressOutput);
        $this->assertStringContainsString('Loaded the sample data.', $addressOutput);
        $this->assertSame(0, $bothExitCode, $bothOutput);
        $this->assertSame(1, substr_count($bothOutput, 'The development site is reached from other machines (MH_DEV_ADDRESS is 192.0.2.1 and MH_DEV_SECOND_ADDRESS is 192.0.2.1), and the sample admin\'s password is known to everyone.'));
        $this->assertStringContainsString('https://192.0.2.1:8191/signIn/return', $bothOutput);
        $this->assertStringContainsString('https://192.0.2.1:8191/signIn/return', $bothOutput);
        $this->assertStringNotContainsString('192.0.2.1', $addressOutput);
        $this->assertSame(1, substr_count($loopbackOutput, 'MH_DEV_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.'));
        $this->assertStringNotContainsString('https://127.0.0.1', $loopbackOutput);
    }

    public function test_release_off_a_terminal_needs_force(): void
    {
        $folder = $this->useCopiedDatabaseFolder(true);

        [$exitCode, $output] = $this->runCommand('mh:db:release');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--force', $output);
        $this->assertSame($this->migrationFiles(base_path('database')), $this->migrationFiles($folder));
    }

    public function test_release_answered_no_on_a_terminal_changes_nothing(): void
    {
        $folder = $this->useCopiedDatabaseFolder(true);

        [$exitCode, $output] = $this->runCommand('mh:db:release', [], "no\n");

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Nothing was done.', $output);
        $this->assertSame($this->migrationFiles(base_path('database')), $this->migrationFiles($folder));
        $this->assertDirectoryDoesNotExist($folder.'/schema');
    }

    public function test_release_folds_the_migrations_into_a_base_file_that_installs_with_a_closed_probe(): void
    {
        $folder = $this->useCopiedDatabaseFolder(true);

        [$exitCode, $output] = $this->runCommand('mh:db:release', ['--force' => true]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertFileExists($folder.'/schema/pgsql-schema.sql');
        $this->assertDirectoryDoesNotExist($folder.'/migrations');
        $this->assertStringNotContainsString(DatabaseHostDiskProbe::FUNCTION_NAME, (string) file_get_contents($folder.'/schema/pgsql-schema.sql'));
        $this->assertDirectoryExists(base_path('database/migrations'), 'The release touched the checkout.');
        $this->assertIsInt($this->app->make(DatabaseHostDisk::class)->measure()->freeBytes, 'The probe is back in the released database.');

        $scratch = TestRun::current()->name.'d';
        $guard = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $guard->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);
            [$installExitCode, $installOutput] = $this->runCommand('mh:db:install');

            $this->assertSame(0, $installExitCode, $installOutput);
            $this->assertTrue(Schema::hasTable('audit_entries'));
            $probe = DB::selectOne('SELECT pg_get_userbyid(proowner) AS owner, proacl::text AS acl FROM pg_proc WHERE proname = ?', [DatabaseHostDiskProbe::FUNCTION_NAME]);
            $this->assertIsObject($probe, 'Loading the base file did not install the probe.');
            /** @var object{owner: string, acl: string} $probe */
            $owner = DB::scalar('SELECT current_user');
            $this->assertSame($owner, $probe->owner);
            $this->assertSame('{'.$owner.'=X/'.$owner.'}', $probe->acl, 'The probe is executable by more than its owner.');
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $guard->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_a_name_that_matches_several_migrations_or_none_is_refused(): void
    {
        [$severalExitCode, $severalOutput] = $this->runCommand('mh:db:reapply', ['name' => '0001_01_01']);
        [$noneExitCode, $noneOutput] = $this->runCommand('mh:db:redefer', ['name' => 'nothing_is_called_this']);
        [$nameless, $namelessOutput] = $this->runCommand('mh:db:redefer');

        $this->assertSame(1, $severalExitCode);
        $this->assertStringContainsString('give more of the name', $severalOutput);
        $this->assertSame(1, $noneExitCode);
        $this->assertStringContainsString('No migration here matches', $noneOutput);
        $this->assertSame(1, $nameless);
        $this->assertStringContainsString('mh db redefer', $namelessOutput);
    }

    public function test_a_folder_of_migrations_must_be_an_absolute_path(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => ['relative/folder']]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('absolute path', $output);
    }

    public function test_reapply_runs_an_applied_migration_again_in_development(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:reapply', ['name' => 'create_database_host_disk_probe']);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(1, DB::table('migrations')->where('migration', '0001_01_01_000002_create_database_host_disk_probe')->count());
    }

    public function test_reapply_that_fails_leaves_the_migration_recorded_as_applied(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:reapply', ['name' => 'create_migration_steps_table']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('recorded as applied, as it was', $output);
        $this->assertSame(1, DB::table('migrations')->where('migration', '0001_01_01_000001_create_migration_steps_table')->count());
    }

    public function test_an_upgrade_whose_session_is_lost_between_migrations_stops_and_never_goes_on_unlocked(): void
    {
        $folder = __DIR__.'/migrations/upgradeLosesSession';

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$folder]]);

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('session that held the upgrade lock was lost', $output);
        $this->assertFalse(Schema::hasTable('after_session_lost'), 'The next migration applied in a session without the lock.');
        $this->assertSame(0, DB::table('migrations')->where('migration', '0002_01_01_000016_after_session_lost')->count());
        $this->assertFalse($this->app->make(NamedLock::class)->isHeld(UpgradeCommand::UPGRADE_LOCK));
    }

    /**
     * Point this test's application at a database folder of its own inside the run's temp directory, so
     * a command that deletes migration files can never reach the checkout's.
     *
     * @param  bool  $withMigrations  Whether the folder gets a copy of the checkout's migrations.
     * @return string The folder.
     */
    private function useCopiedDatabaseFolder(bool $withMigrations): string
    {
        $folder = TestRun::current()->temporaryDirectory.'/database-'.bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($folder.'/migrations', 0700, true));
        if ($withMigrations) {
            foreach (glob(base_path('database/migrations').'/*.php') ?: [] as $file) {
                $this->assertTrue(copy($file, $folder.'/migrations/'.basename($file)));
            }
        }
        $this->app->useDatabasePath($folder);

        return $folder;
    }

    /**
     * The migration files under a database folder, by name.
     *
     * @param  string  $folder  The database folder.
     * @return list<string>
     */
    private function migrationFiles(string $folder): array
    {
        return array_map(basename(...), glob($folder.'/migrations/*.php') ?: []);
    }

    /**
     * A connection to the database server holding the lock of a database's name, so that another run's
     * reaper, which drops a database of a run's name whose lock is free, leaves it alone; the test drops
     * the database itself when done.
     *
     * @param  string  $name  The database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
