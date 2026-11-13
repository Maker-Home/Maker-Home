<?php

/*
 * For the tests only: a migration whose steps count every time they run, with no guard against running
 * twice, so two upgrades started at once can be seen to run each step once between them.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Make the table the steps write.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_race (id bigserial PRIMARY KEY, position integer NOT NULL, process integer NOT NULL)');
    }

    /**
     * Two steps, each writing a row each time it runs.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Count 1', 'INSERT INTO deferred_race (position, process) VALUES (1, pg_backend_pid())'),
            DeferredStep::sql('Count 2', 'INSERT INTO deferred_race (position, process) VALUES (2, pg_backend_pid())'),
        ];
    }

    /**
     * Count the cleanup too.
     */
    #[Override]
    public function cleanup(): void
    {
        DB::insert('INSERT INTO deferred_race (position, process) VALUES (0, pg_backend_pid())');
    }
};
