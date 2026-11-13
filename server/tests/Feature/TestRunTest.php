<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * A Feature test runs in a world of its own: the run's database, migrated, and the run's temp directory.
 */
final class TestRunTest extends TestCase
{
    public function test_the_database_is_the_runs_own_and_migrated(): void
    {
        $run = TestRun::current();

        $this->assertSame($run->name, DB::connection()->getDatabaseName());
        $this->assertSame($run->name, DB::scalar('SELECT current_database()'));
        $this->assertTrue(Schema::hasTable('migrations'));
        $this->assertMatchesRegularExpression('/^mh_test(run|keep)_[0-9a-f]{12}$/', $run->name);
    }

    public function test_the_temp_directory_and_storage_are_the_runs_own(): void
    {
        $run = TestRun::current();

        $this->assertSame($run->temporaryDirectory, rtrim(sys_get_temp_dir(), '/'));
        $this->assertSame($run->temporaryDirectory.'/storage', storage_path());
        $this->assertFileExists($run->temporaryDirectory.'/run.lock');
    }

    public function test_a_second_test_finds_the_database_already_made_and_migrated(): void
    {
        $this->assertFalse(TestRun::current()->prepareDatabase());
        $this->assertFalse(TestRun::current()->claimMigration());
        $this->assertGreaterThan(0, DB::table('migrations')->count());
    }
}
