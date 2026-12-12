<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Jobs\Imports\RunImport;
use App\Support\JobQueue\QueuedJobDetails;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\Support\JobQueue\BoundlessJob;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\TestCase;

/**
 * The migration that moves an import run waiting on another queue to the queue of import runs
 * (docs/design.md R86): a run pushed before runs had a connection of their own is then taken only by
 * the import worker, and a run a worker holds and every other job stay where they are.
 */
final class WaitingImportRunsMoveTest extends TestCase
{
    public function test_a_waiting_run_moves_to_the_queue_of_import_runs_and_nothing_else_moves(): void
    {
        $queue = 'beforeOwnConnection-'.bin2hex(random_bytes(6));
        $dispatcher = $this->app->make(Dispatcher::class);
        DB::transaction(function () use ($dispatcher, $queue): void {
            $dispatcher->dispatch((new RunImport('h4Tq9ZsLw2RxK7nVb5McJt', 1800))->onConnection('database')->onQueue($queue));
            $dispatcher->dispatch((new RunImport('h4Tq9ZsLw2RxK7nVb5McJu', 1800))->onConnection('database')->onQueue($queue));
            $dispatcher->dispatch((new WriteThingJob('stays-'.$queue))->onQueue($queue));
            // A payload with an escaped NUL in it, which no JSON type of the database reads.
            $dispatcher->dispatch((new BoundlessJob('stays-'.$queue))->onQueue($queue));
        });
        $held = $this->app->make(QueueFactory::class)->connection('database')->pop($queue);
        $this->assertNotNull($held, 'A worker holds the first run.');
        $ids = static fn (string $onQueue): array => DB::table('jobs')->where('queue', $onQueue)->orderBy('id')->pluck('payload')
            ->map(static fn (string $payload): ?string => QueuedJobDetails::fromPayload((array) json_decode($payload, true))?->id)->all();
        [$heldId, $waitingId, $otherId, $boundlessId] = $ids($queue);

        $migration = require database_path('migrations/2026_11_14_400600_move_waiting_import_runs_to_their_own_queue.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $up = [$migration, 'up'];
        $this->assertIsCallable($up);
        $up();

        $this->assertSame([$heldId, $otherId, $boundlessId], $ids($queue), 'The run a worker holds and the other jobs stay.');
        $this->assertContains($waitingId, $ids('imports'), 'The waiting run is on the queue of import runs as it was then named, which a later migration moves on.');
    }
}
