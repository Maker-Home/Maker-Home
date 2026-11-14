<?php

/*
 * For the tests only: a migration whose one deferred step writes a row, applied by a process that dies
 * before it schedules the step, so a test reads back that the next upgrade runs it.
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
        DB::statement('CREATE TABLE production_steps_left_waiting (id bigserial PRIMARY KEY, written_by text NOT NULL)');
    }

    /**
     * One step.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [DeferredStep::sql('Write the probe', "INSERT INTO production_steps_left_waiting (written_by) VALUES ('step')")];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
