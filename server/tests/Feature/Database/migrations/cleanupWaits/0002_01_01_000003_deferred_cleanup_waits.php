<?php

/*
 * For the tests only: a migration whose second step fails until the test opens a gate, so the cleanup
 * can be seen to wait for every step. The cleanup marks the table it would drop in real use.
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
     * Make the gate and the table the steps write.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_cleanup_gate (opened boolean PRIMARY KEY)');
        DB::statement('CREATE TABLE deferred_cleanup_waits (marker text PRIMARY KEY)');
    }

    /**
     * Three steps; the second fails while the gate is shut.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write step 1', "INSERT INTO deferred_cleanup_waits VALUES ('step 1') ON CONFLICT DO NOTHING"),
            DeferredStep::closure('Write step 2 once the gate is open', function (ConnectionInterface $connection): void {
                if ($connection->table('deferred_cleanup_gate')->where('opened', true)->doesntExist()) {
                    throw new RuntimeException('The gate is shut.');
                }
                $connection->insert("INSERT INTO deferred_cleanup_waits VALUES ('step 2') ON CONFLICT DO NOTHING");
            }),
            DeferredStep::sql('Write step 3', "INSERT INTO deferred_cleanup_waits VALUES ('step 3') ON CONFLICT DO NOTHING"),
        ];
    }

    /**
     * Mark that the cleanup ran.
     */
    #[Override]
    public function cleanup(): void
    {
        DB::insert("INSERT INTO deferred_cleanup_waits VALUES ('cleanup') ON CONFLICT DO NOTHING");
    }
};
