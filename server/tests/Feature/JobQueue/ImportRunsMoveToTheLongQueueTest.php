<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Jobs\Imports\RunImport;
use App\Support\JobQueue\LongQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\TestCase;

/**
 * The migration that moves the jobs of the import runs' old connection, `imports`, to the connection of
 * long jobs (docs/design.md section 5.5, OPS-20): a run waiting under the old name is then taken by the
 * long worker, carrying the new name, a failed run that named the old one names the new, and every other
 * job stays where it is.
 */
final class ImportRunsMoveToTheLongQueueTest extends TestCase
{
    public function test_a_run_under_the_old_name_moves_to_the_long_queue_with_the_new_name_and_nothing_else_moves(): void
    {
        // The connection as the code before named it, so a run carries the old name as it did then.
        config(['queue.connections.imports' => ['queue' => 'imports'] + (array) config('queue.connections.'.LongQueue::CONNECTION)]);
        $other = 'staysWhereItIs-'.bin2hex(random_bytes(6));
        $dispatcher = $this->app->make(Dispatcher::class);
        DB::transaction(function () use ($dispatcher, $other): void {
            $dispatcher->dispatch((new RunImport('h4Tq9ZsLw2RxK7nVb5McJv', 1800))->onConnection('imports')->onQueue('imports'));
            $dispatcher->dispatch((new WriteThingJob('stays-'.$other))->onQueue($other));
        });
        $waiting = DB::table('jobs')->where('queue', 'imports')->orderByDesc('id')->first(['id', 'payload']);
        $this->assertNotNull($waiting);
        $this->assertSame(['imports', 'imports'], $this->named((string) $waiting->payload), 'The run carries the old name.');
        $uuid = $this->app->make(FailedJobProviderInterface::class)->log('imports', 'imports', (string) $waiting->payload, new \RuntimeException('A run that failed under the old name.'));

        $migration = require database_path('migrations/2026_11_18_474101_move_import_runs_to_the_long_queue.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $up = [$migration, 'up'];
        $this->assertIsCallable($up);
        $up();

        $moved = DB::table('jobs')->where('id', $waiting->id)->first(['queue', 'payload']);
        $this->assertNotNull($moved);
        $this->assertSame(LongQueue::CONNECTION, $moved->queue, 'The waiting run is on the long queue.');
        $this->assertSame([LongQueue::CONNECTION, LongQueue::CONNECTION], $this->named((string) $moved->payload), 'And carries the new name.');
        $this->assertSame(1, DB::table('jobs')->where('queue', $other)->count(), 'Another job stays.');
        $failed = DB::table('failed_jobs')->where('uuid', $uuid)->first(['connection', 'queue', 'payload']);
        $this->assertNotNull($failed);
        $this->assertSame([LongQueue::CONNECTION, LongQueue::CONNECTION], [$failed->connection, $failed->queue], 'The failed run names the new connection and queue.');
        $this->assertSame([LongQueue::CONNECTION, LongQueue::CONNECTION], $this->named((string) $failed->payload));
    }

    /**
     * The connection and the queue a payload's run carries.
     *
     * @param  string  $payload  The payload's JSON text.
     * @return array{?string, ?string}
     */
    private function named(string $payload): array
    {
        $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $data = $decoded['data'] ?? null;
        $this->assertIsArray($data);
        $command = $data['command'] ?? null;
        $this->assertIsString($command);
        $run = unserialize($command, ['allowed_classes' => [RunImport::class]]);
        $this->assertInstanceOf(RunImport::class, $run);

        return [$run->connection, $run->queue];
    }
}
