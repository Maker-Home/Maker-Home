<?php

/*
 * For the tests only: a migration that is never applied, whose one deferred step and cleanup would fail
 * if they ran, since the table they write is made by its up(). A test reads back that a scheduled run of
 * its steps ran nothing.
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
        DB::statement('CREATE TABLE scheduling_pending_probe (id bigserial PRIMARY KEY, written_by text NOT NULL)');
    }

    /**
     * One step.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [DeferredStep::sql('Write the probe', "INSERT INTO scheduling_pending_probe (written_by) VALUES ('step')")];
    }

    /**
     * Drop the table, as a cleanup that may only follow the migration would.
     */
    #[Override]
    public function cleanup(): void
    {
        DB::statement('DROP TABLE scheduling_pending_probe');
    }
};
