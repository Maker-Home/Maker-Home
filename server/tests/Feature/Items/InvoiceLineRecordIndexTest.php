<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\HasDeferredSteps;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The index on the record each invoice line is for: its deferred step runs twice and leaves one valid index, through
 * which a take reads an earlier take's unsettled charge (PAY-16, SVC-2, OPS-11).
 */
final class InvoiceLineRecordIndexTest extends RecurringItemsTestCase
{
    private const string MIGRATION = '2026_11_19_504101_index_what_each_invoice_line_is_for.php';

    private const string INDEX = 'invoice_lines_for_record_index';

    public function test_the_step_run_twice_leaves_one_valid_index_and_the_take_s_check_reads_through_it(): void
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

        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'from "charges"') && str_contains($query->sql, '"invoice_lines"."for_record"')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $as), $as)->assertStatus(202);
        $this->assertNotSame([], $statements, 'A statement reads whether an earlier charge is not settled.');
        [$sql, $bindings] = $statements[0];

        $plan = DB::transaction(static function () use ($sql, $bindings): string {
            // Too few rows for the planner to choose the index by itself: this asks only whether it can.
            DB::statement('SET LOCAL enable_seqscan = off');

            return implode("\n", array_map(static fn (\stdClass $line): string => (string) ($line->{'QUERY PLAN'} ?? ''), DB::select('EXPLAIN '.$sql, $bindings)));
        });
        $this->assertStringContainsString(self::INDEX, $plan, "The lines are read through the index:\n{$plan}");
    }
}
