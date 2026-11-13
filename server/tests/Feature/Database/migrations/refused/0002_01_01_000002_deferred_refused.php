<?php

/*
 * For the tests only: a migration whose second step declares that it needs 2 GB of free disk, so the
 * disk guard refuses it on a fake disk with less, and lets it run once there is room.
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
        DB::statement('CREATE TABLE deferred_refused (position integer PRIMARY KEY)');
    }

    /**
     * Two steps; the second needs 2 GB.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write 1', 'INSERT INTO deferred_refused (position) VALUES (1) ON CONFLICT DO NOTHING'),
            DeferredStep::sql('Write 2', 'INSERT INTO deferred_refused (position) VALUES (2) ON CONFLICT DO NOTHING', '2GB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
