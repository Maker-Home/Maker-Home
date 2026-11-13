<?php

/*
 * For the tests only: a migration with one step, run while another connection holds its lock.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Make the table the step writes.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_busy (position integer PRIMARY KEY)');
    }

    /**
     * One step.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [DeferredStep::sql('Write 1', 'INSERT INTO deferred_busy VALUES (1) ON CONFLICT DO NOTHING')];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
