<?php

/*
 * For the tests only: a migration whose three deferred steps each write their position, two as SQL
 * and one as a closure, and whose cleanup writes 0, so the order they ran in can be read back.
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
     * Make the table the steps write.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_in_order (id bigserial PRIMARY KEY, position integer NOT NULL)');
    }

    /**
     * Three steps, in order.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write 1', 'INSERT INTO deferred_in_order (position) VALUES (1)'),
            DeferredStep::closure('Write 2', function (ConnectionInterface $connection): void {
                $connection->insert('INSERT INTO deferred_in_order (position) VALUES (2)');
            }, '1KB'),
            DeferredStep::sql('Write 3', 'INSERT INTO deferred_in_order (position) VALUES (3)'),
        ];
    }

    /**
     * Write 0.
     */
    #[Override]
    public function cleanup(): void
    {
        DB::insert('INSERT INTO deferred_in_order (position) VALUES (0)');
    }
};
