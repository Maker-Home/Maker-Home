<?php

/*
 * For the tests only: a migration whose steps succeed, so asking for them again while another process
 * holds their lock can be seen to change nothing of their record.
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
        DB::statement('CREATE TABLE deferred_held (position integer PRIMARY KEY)');
    }

    /**
     * Two steps, each writing its row once.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write 1', 'INSERT INTO deferred_held VALUES (1) ON CONFLICT DO NOTHING'),
            DeferredStep::sql('Write 2', 'INSERT INTO deferred_held VALUES (2) ON CONFLICT DO NOTHING'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
