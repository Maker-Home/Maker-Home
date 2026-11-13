<?php

/*
 * For the tests only: one of two files of the same migration, this one with three steps, as if the applied migration had been changed afterwards, so
 * a run can be seen to refuse a migration whose steps differ from those recorded.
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
        DB::statement('CREATE TABLE IF NOT EXISTS deferred_count_changed (position integer PRIMARY KEY)');
    }

    /**
     * The steps.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write 1', 'INSERT INTO deferred_count_changed VALUES (1) ON CONFLICT DO NOTHING'),
            DeferredStep::sql('Write 2', 'INSERT INTO deferred_count_changed VALUES (2) ON CONFLICT DO NOTHING'),
            DeferredStep::sql('Write 3', 'INSERT INTO deferred_count_changed VALUES (3) ON CONFLICT DO NOTHING'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
