<?php

/*
 * For the tests only: a migration whose chunked step fills a column a hundred rows at a time, as a real
 * backfill would, so running it again can be seen to change nothing.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Make the table with 250 rows to fill.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_run_twice (id integer PRIMARY KEY, doubled integer)');
        DB::statement('INSERT INTO deferred_run_twice (id) SELECT n FROM generate_series(1, 250) AS n');
    }

    /**
     * Fill the column in chunks, then add an index without locking the table.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::chunkedSql(
                'Fill doubled, a hundred rows at a time',
                'UPDATE deferred_run_twice SET doubled = id * 2 WHERE id IN (SELECT id FROM deferred_run_twice WHERE doubled IS NULL ORDER BY id LIMIT 100)',
            ),
            DeferredStep::sql('Index doubled', 'CREATE INDEX CONCURRENTLY IF NOT EXISTS deferred_run_twice_doubled ON deferred_run_twice (doubled)'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
