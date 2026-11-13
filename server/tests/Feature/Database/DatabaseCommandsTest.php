<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Support\Database\RuntimeEnvironment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The `mh db` commands' own answers, through artisan against the run's own database.
 */
final class DatabaseCommandsTest extends TestCase
{
    public function test_the_framework_tables_and_the_step_record_exist_after_migrating(): void
    {
        foreach (['cache', 'cache_locks', 'jobs', 'failed_jobs', 'sessions', 'migration_steps'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('jobs', ['queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']));
        $this->assertTrue(Schema::hasColumns('migration_steps', ['migration', 'kind', 'position', 'state', 'attempts', 'error', 'started_at', 'ended_at']));
    }

    public function test_status_counts_the_migrations_and_shows_the_free_disk(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:status');

        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/\d+ migrations applied, 0 pending\./', $output);
        $this->assertStringContainsString('0001_01_01_000001_create_migration_steps_table', $output);
        $this->assertStringContainsString('The database host has', $output);
    }

    public function test_install_refuses_a_database_that_has_tables(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:install');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('already has', $output);
        $this->assertStringContainsString('mh db upgrade', $output);
    }

    public function test_create_makes_a_database_and_installs_into_it(): void
    {
        $name = TestRun::current()->name.'c';
        // Held so that another run's reaper, which drops a database of a run's name whose lock is free,
        // leaves this one alone; dropped here when done.
        $guard = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $guard->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        try {
            [$exitCode, $output] = $this->runCommand('mh:db:create', ['name' => $name, '--load-samples' => true]);
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Install complete.', $output);
            $this->assertStringContainsString('There are no samples to load yet', $output);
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

    public function test_create_refuses_a_name_that_is_not_a_plain_identifier(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:create', ['name' => 'Bad-Name']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('is not a database name', $output);
    }

    public function test_reapply_release_and_samples_are_refused_in_production(): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment('production'));

        [$reapplyExitCode, $reapplyOutput] = $this->runCommand('mh:db:reapply', ['name' => 'create_framework_tables']);
        [$releaseExitCode, $releaseOutput] = $this->runCommand('mh:db:release', ['--force' => true]);
        [$installExitCode, $installOutput] = $this->runCommand('mh:db:install', ['--load-samples' => true]);

        $this->assertSame(1, $reapplyExitCode);
        $this->assertStringContainsString('refused in production', $reapplyOutput);
        $this->assertSame(1, $releaseExitCode);
        $this->assertStringContainsString('refused in production', $releaseOutput);
        $this->assertSame(1, $installExitCode);
        $this->assertStringContainsString('refused in production', $installOutput);
    }

    public function test_release_off_a_terminal_needs_force(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:release');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--force', $output);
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
}
