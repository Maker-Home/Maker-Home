<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\DatabaseHostDisk;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The database host's own report of its free disk, through the probe the migrations installed.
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
            DB::statement('DROP FUNCTION mh_database_host_free_bytes()');
            $measurement = $disk->measure();
            $this->assertSame(1, (int) DB::scalar('SELECT 1'));
        } finally {
            DB::rollBack();
        }

        $this->assertNull($measurement->freeBytes);
        $this->assertStringContainsString('is not installed', $measurement->detail);
        $this->assertStringContainsString('create_database_host_disk_probe', $measurement->detail);
        $this->assertIsInt($disk->measure()->freeBytes, 'The rollback put the probe back.');
    }
}
