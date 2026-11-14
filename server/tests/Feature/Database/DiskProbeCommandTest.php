<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\DatabaseHostDisk;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DiskProbeInstaller;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\DiskMeasurement;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `mh db disk-probe` prints what a database superuser runs, and what it prints, run as one, installs the
 * probe and lets the server's account read the disk. Each case that changes the database does so inside
 * a transaction it rolls back, so the role it makes and the probe it removes are back as they were.
 */
final class DiskProbeCommandTest extends TestCase
{
    public function test_it_prints_the_probe_and_the_grant_to_the_servers_own_account_and_nothing_else(): void
    {
        $database = config('database.connections.pgsql.database');
        $account = config('database.connections.pgsql.username');
        $this->assertIsString($database);
        $this->assertIsString($account);

        [$exitCode, $output] = $this->runCommand('mh:db:disk-probe');

        $this->assertSame(0, $exitCode, $output);
        $lines = explode("\n", rtrim($output, "\n"));
        $this->assertSame("-- The disk probe for the database {$database}, run once by a database superuser, in one transaction.", $lines[0]);
        $this->assertSame('SET LOCAL search_path TO "public";', $lines[1]);
        $this->assertSame(DatabaseHostDiskProbe::removeStatement().';', $lines[2], 'Any probe there is removed first, so the new one is the superuser\'s.');
        $this->assertStringContainsString('CREATE OR REPLACE FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'()', $output);
        $this->assertStringContainsString(DatabaseHostDiskProbe::body(), $output, 'The body is the one the installer writes, byte for byte.');
        $this->assertStringContainsString('REVOKE ALL ON FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() FROM PUBLIC;', $output);
        $this->assertSame('GRANT EXECUTE ON FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() TO "'.$account.'";', end($lines));
    }

    public function test_an_account_name_with_a_quote_is_quoted_and_never_ends_the_statement(): void
    {
        config(['database.connections.pgsql.username' => 'odd"name']);

        [$exitCode, $output] = $this->runCommand('mh:db:disk-probe');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringEndsWith('TO "odd""name";'."\n", $output);
    }

    public function test_with_no_account_set_it_prints_no_statement(): void
    {
        config(['database.connections.pgsql.username' => '']);

        [$exitCode, $output] = $this->runCommand('mh:db:disk-probe');

        $this->assertSame(1, $exitCode);
        $this->assertStringNotContainsString('CREATE', $output);
        $this->assertStringContainsString('MH_DB_USERNAME', $output);
    }

    public function test_what_it_prints_installs_the_probe_for_an_account_that_is_not_a_superuser(): void
    {
        $role = 'mh_probe_granted_'.bin2hex(random_bytes(6));
        $migrations = $this->app->make(MigrationWindow::class);
        $installer = $this->app->make(DiskProbeInstaller::class);
        DB::beginTransaction();
        try {
            $migrations->during(static fn (): bool => DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER"));
            $installer->remove();
            config(['database.connections.pgsql.username' => $role]);
            [$exitCode, $output] = $this->runCommand('mh:db:disk-probe');
            $this->assertSame(0, $exitCode, $output);

            // One statement at a time, as psql sends them: each ends a line with ; before the next begins.
            $statements = preg_split('/;\n(?=SET |DROP |CREATE |REVOKE |GRANT |\z)/', rtrim($output)) ?: [];
            $this->assertCount(5, $statements);
            $migrations->during(static function () use ($statements): void {
                foreach ($statements as $statement) {
                    DB::statement(rtrim($statement, ';'));
                }
            });
            DB::statement("SET LOCAL ROLE {$role}");
            $measurement = $this->app->make(DatabaseHostDisk::class)->measure();
            DB::statement('RESET ROLE');
            $stale = $installer->installedProbeIsStale();
        } finally {
            DB::rollBack();
        }

        $this->assertInstanceOf(DiskMeasurement::class, $measurement);
        $this->assertIsInt($measurement->freeBytes, $measurement->detail);
        $this->assertGreaterThan(0, $measurement->freeBytes);
        $this->assertFalse($stale, 'What it printed is the probe the installer writes now.');
        $this->assertIsInt($this->app->make(DatabaseHostDisk::class)->measure()->freeBytes, 'The rollback put the probe back.');
    }

    public function test_what_it_prints_repairs_a_probe_a_restore_left_owned_by_the_servers_account(): void
    {
        $role = 'mh_probe_restorer_'.bin2hex(random_bytes(6));
        $migrations = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            // As pg_restore --no-owner leaves it: the probe is there, owned by the account that restored it.
            $migrations->during(static function () use ($role): void {
                DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER");
                DB::statement('ALTER FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME."() OWNER TO {$role}");
            });
            config(['database.connections.pgsql.username' => $role]);
            DB::statement("SET LOCAL ROLE {$role}");
            $before = $this->app->make(DatabaseHostDisk::class)->measure();
            DB::statement('RESET ROLE');
            [$exitCode, $output] = $this->runCommand('mh:db:disk-probe');
            $statements = preg_split('/;\n(?=SET |DROP |CREATE |REVOKE |GRANT |\z)/', rtrim($output)) ?: [];
            $migrations->during(static function () use ($statements): void {
                foreach ($statements as $statement) {
                    DB::statement(rtrim($statement, ';'));
                }
            });
            $owner = DB::selectOne('SELECT pg_roles.rolsuper AS superuser FROM pg_proc JOIN pg_roles ON pg_roles.oid = pg_proc.proowner WHERE pg_proc.proname = ?', [DatabaseHostDiskProbe::FUNCTION_NAME]);
            DB::statement("SET LOCAL ROLE {$role}");
            $after = $this->app->make(DatabaseHostDisk::class)->measure();
            DB::statement('RESET ROLE');
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, $exitCode, $output);
        $this->assertNull($before->freeBytes, 'A probe its own non-superuser owner runs cannot run df.');
        $this->assertIsObject($owner);
        $this->assertTrue($owner->superuser ?? null, 'The probe is the superuser\'s again.');
        $this->assertIsInt($after->freeBytes, $after->detail);
    }
}
