<?php

/*
 * For the tests only: a migration whose step loses its database session part way, as a dropped
 * connection would, and then tries to write, so the run can be seen to stop rather than carry on in a
 * new session without its lock.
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
        DB::statement('CREATE TABLE deferred_lose_session (position integer PRIMARY KEY)');
    }

    /**
     * One step that has another session end its own, then writes.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::closure('Write after the session is lost', function (ConnectionInterface $connection): void {
                $own = $connection->selectOne('SELECT pg_backend_pid() AS pid');
                $other = new PDO(
                    'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.$connection->getDatabaseName(),
                    (string) getenv('MH_DB_USERNAME'),
                    (string) getenv('MH_DB_PASSWORD'),
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                );
                $other->prepare('SELECT pg_terminate_backend(?, 10000)')->execute([is_object($own) ? (int) ($own->pid ?? 0) : 0]);
                $connection->insert('INSERT INTO deferred_lose_session VALUES (1)');
            }),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
