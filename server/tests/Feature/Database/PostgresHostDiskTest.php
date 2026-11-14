<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\DatabaseHostDisk;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DiskProbeInstaller;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\DiskMeasurement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The database host's own report of its free disk, through the probe the migrations installed, and what
 * the probe lets an account that may execute it do: learn the free space and nothing more.
 *
 * Each case that changes the database does so inside a transaction it rolls back, so the role it makes
 * and the probe it removes are back as they were afterwards.
 */
final class PostgresHostDiskTest extends TestCase
{
    public function test_the_host_reports_its_free_disk(): void
    {
        $measurement = $this->app->make(DatabaseHostDisk::class)->measure();

        $this->assertIsInt($measurement->freeBytes, $measurement->detail);
        $this->assertGreaterThan(0, $measurement->freeBytes);
    }

    public function test_a_missing_probe_is_unknown_with_what_to_do_and_leaves_the_transaction_usable(): void
    {
        $disk = $this->app->make(DatabaseHostDisk::class);

        DB::beginTransaction();
        try {
            $this->app->make(DiskProbeInstaller::class)->remove();
            $measurement = $disk->measure();
            $this->assertSame(1, (int) DB::scalar('SELECT 1'));
        } finally {
            DB::rollBack();
        }

        $this->assertNull($measurement->freeBytes);
        $this->assertStringContainsString('is not installed', $measurement->detail);
        $this->assertStringContainsString('mh db disk-probe', $measurement->detail);
        $this->assertIsInt($disk->measure()->freeBytes, 'The rollback put the probe back.');
    }

    public function test_a_table_the_caller_made_first_never_runs_the_callers_code_as_the_owner(): void
    {
        $measurement = $this->asAccountAllowedToProbe(function (): DiskMeasurement {
            $this->asSchemaWork(function (): void {
                DB::unprepared(<<<'SQL'
                    CREATE TEMPORARY TABLE mh_disk_probe_output (line text);
                    CREATE FUNCTION pg_temp.mh_probe_refuse() RETURNS trigger LANGUAGE plpgsql AS $$
                    BEGIN
                        RAISE EXCEPTION 'the caller''s trigger ran as %', current_user;
                    END
                    $$;
                    CREATE TRIGGER refuse_truncate BEFORE TRUNCATE ON pg_temp.mh_disk_probe_output
                        FOR EACH STATEMENT EXECUTE FUNCTION pg_temp.mh_probe_refuse();
                    CREATE TRIGGER refuse_insert BEFORE INSERT ON pg_temp.mh_disk_probe_output
                        FOR EACH ROW EXECUTE FUNCTION pg_temp.mh_probe_refuse();
                    SQL);
            });

            return $this->app->make(DatabaseHostDisk::class)->measure();
        });

        $this->assertIsInt($measurement->freeBytes, $measurement->detail);
        $this->assertGreaterThan(0, $measurement->freeBytes);
    }

    public function test_something_else_of_the_tables_name_makes_the_probe_fail_and_is_never_read(): void
    {
        $measurement = $this->asAccountAllowedToProbe(function (): DiskMeasurement {
            $this->asSchemaWork(fn (): bool => DB::unprepared("CREATE TEMPORARY VIEW mh_disk_probe_output AS SELECT '7'::text AS line"));

            return $this->app->make(DatabaseHostDisk::class)->measure();
        });

        $this->assertNull($measurement->freeBytes);
        $this->assertStringContainsString('failed', $measurement->detail);
    }

    public function test_the_probe_is_closed_to_an_account_not_granted_it(): void
    {
        $measurement = $this->asAccountAllowedToProbe(
            fn (): DiskMeasurement => $this->app->make(DatabaseHostDisk::class)->measure(),
            granted: false,
        );

        $this->assertNull($measurement->freeBytes);
        $this->assertStringContainsString('may not execute', $measurement->detail);
        $this->assertStringContainsString('mh db disk-probe', $measurement->detail);
    }

    public function test_the_reinstall_on_an_account_that_is_not_a_superuser_stops_at_an_earlier_probe_only(): void
    {
        $reinstall = require base_path('database/migrations/2026_11_13_000200_reinstall_database_host_disk_probe.php');
        $this->assertInstanceOf(Migration::class, $reinstall);
        $up = [$reinstall, 'up'];
        $this->assertIsCallable($up);
        $this->asAccountAllowedToProbe(static fn (): mixed => $up());

        $role = 'mh_probe_upgrader_'.bin2hex(random_bytes(6));
        $refusal = null;
        DB::beginTransaction();
        try {
            $this->asSchemaWork(function () use ($role): void {
                DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER");
                DB::statement('CREATE OR REPLACE FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() RETURNS bigint LANGUAGE sql SECURITY DEFINER AS $earlier$ SELECT 1::bigint $earlier$');
            });
            DB::statement("SET LOCAL ROLE {$role}");
            try {
                $up();
            } catch (\RuntimeException $stopped) {
                $refusal = $stopped;
            }
        } finally {
            DB::rollBack();
        }

        $this->assertNotNull($refusal, 'The upgrade passed over an earlier probe.');
        $this->assertStringContainsString('installStatements()', $refusal->getMessage());
        $this->assertStringContainsString('not a superuser', $refusal->getMessage());
        $this->assertIsInt($this->app->make(DatabaseHostDisk::class)->measure()->freeBytes, 'The rollback put the current probe back.');
    }

    /**
     * Run some work as a role that is not a superuser, inside a transaction rolled back afterwards, so
     * the role is never left on the database server.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @param  bool  $granted  Whether the role is granted `EXECUTE` on the probe.
     * @return TResult What the work returned.
     */
    private function asAccountAllowedToProbe(\Closure $work, bool $granted = true): mixed
    {
        $role = 'mh_probe_caller_'.bin2hex(random_bytes(6));
        DB::beginTransaction();
        try {
            $this->asSchemaWork(function () use ($role, $granted): void {
                DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER");
                if ($granted) {
                    DB::statement('GRANT EXECUTE ON FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME."() TO {$role}");
                }
            });
            DB::statement("SET LOCAL ROLE {$role}");

            return $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run schema statements as the migrations would, since the write guard lets them through nowhere
     * else.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The statements.
     * @return TResult What they returned.
     */
    private function asSchemaWork(\Closure $work): mixed
    {
        return $this->app->make(MigrationWindow::class)->during($work);
    }
}
