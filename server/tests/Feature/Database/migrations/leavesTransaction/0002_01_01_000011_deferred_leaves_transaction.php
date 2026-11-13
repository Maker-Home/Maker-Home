<?php

/*
 * For the tests only: a migration whose step opens a transaction and leaves it open, which a deferred
 * step never may, so the run can be seen to roll it back and fail the step.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Make the table the step writes.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_leaves_transaction (position integer PRIMARY KEY)');
    }

    /**
     * One step that writes inside a transaction it never ends.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::closure('Write inside a transaction left open', function (ConnectionInterface $connection): void {
                $connection->beginTransaction();
                $connection->insert('INSERT INTO deferred_leaves_transaction VALUES (1) ON CONFLICT DO NOTHING');
            }),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
