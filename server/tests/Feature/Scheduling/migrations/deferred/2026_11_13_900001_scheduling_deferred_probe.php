<?php

/*
 * For the tests only: a migration whose one deferred step writes a row, so a test reads back that the
 * scheduler ran it.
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
        DB::statement('CREATE TABLE scheduling_deferred_probe (id bigserial PRIMARY KEY, written_by text NOT NULL)');
    }

    /**
     * One step.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [DeferredStep::sql('Write the probe', "INSERT INTO scheduling_deferred_probe (written_by) VALUES ('step')")];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
