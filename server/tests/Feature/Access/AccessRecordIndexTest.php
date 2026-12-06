<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\HasDeferredSteps;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Areas\AreasTestCase;

/**
 * The index on the order of the access record (docs/design.md ACC-13, OPS-11): its deferred step, which a
 * test run's database is migrated without, is run here twice, as `mh db redefer` may run it, and leaves
 * one valid index; and the statement a page of the record is read by takes its rows newest first through
 * the index, with no sort of its own.
 */
final class AccessRecordIndexTest extends AreasTestCase
{
    private const string MIGRATION = '2026_11_18_130103_index_the_order_of_access_records.php';

    private const string INDEX = 'access_records_checked_at_id_index';

    public function test_the_step_run_twice_leaves_one_valid_index_and_a_page_is_read_through_it(): void
    {
        $steps = require database_path('migrations/'.self::MIGRATION);
        $this->assertInstanceOf(HasDeferredSteps::class, $steps);
        $window = $this->app->make(MigrationWindow::class);

        // As the runner of deferred steps runs a step: inside its migration's window.
        for ($run = 1; $run <= 2; $run++) {
            foreach ($steps->deferredSteps() as $step) {
                $window->during(static fn (): int => $step->perform(DB::connection()));
            }
        }

        $found = DB::select(
            'SELECT pg_index.indisvalid AS valid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
            WHERE pg_class.relname = ? AND pg_class.relnamespace = current_schema()::regnamespace',
            [self::INDEX],
        );
        $this->assertCount(1, $found);
        $this->assertTrue((bool) $found[0]->valid);

        $admin = $this->admin([...self::everyPermissionOf([Area::Access]), Permission::MembersPersonView]);
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'from "access_records"')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        $this->callOperation('GET', '/api/v1/accessRecords', headers: $admin['headers'])->assertStatus(200);
        $this->app->forgetInstance(ListAccessRecordsRequest::class);
        $this->assertNotSame([], $statements, 'A statement reads the page.');
        [$sql, $bindings] = $statements[0];

        $plan = DB::transaction(static function () use ($sql, $bindings): string {
            // Too few rows for the planner to choose the index by itself: this asks only whether it can.
            DB::statement('SET LOCAL enable_seqscan = off');

            return implode("\n", array_map(static fn (\stdClass $line): string => (string) ($line->{'QUERY PLAN'} ?? ''), DB::select('EXPLAIN '.$sql, $bindings)));
        });
        $this->assertStringContainsString(self::INDEX, $plan, "The page is read through the index:\n{$plan}");
        $this->assertStringNotContainsString('Sort', $plan, "In its order, with no sort:\n{$plan}");
    }
}
