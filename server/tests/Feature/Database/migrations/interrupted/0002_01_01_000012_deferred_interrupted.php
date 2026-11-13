<?php

/*
 * For the tests only: a migration with one step that counts its runs, so a step left recorded as running
 * by a process that died can be seen as interrupted and run again.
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
        DB::statement('CREATE TABLE deferred_interrupted (id bigserial PRIMARY KEY, position integer NOT NULL)');
    }

    /**
     * One step, writing a row each time it runs.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Count 1', 'INSERT INTO deferred_interrupted (position) VALUES (1)'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
