<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\Catalogue\QueueKey;
use Illuminate\Support\Facades\DB;
use Tests\Support\Queues\ConcurrentQueueTaker;

/**
 * Two people taking one queue item at the same moment (docs/design.md QUE-2): each take runs in a
 * process of its own, released together from a gate, so they truly meet. One takes the item and the
 * other is refused with `takenByAnother`; neither fails, and one take is kept.
 */
final class TwoTakesAtOnceTest extends QueuesTestCase
{
    public function test_of_two_takes_at_once_one_wins_and_the_other_is_refused(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        [$first, $second] = [$first['person'], $second['person']];
        $minor = $this->minorWithoutGuardian();
        $gate = 'test.gate:queueTake-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $takers = [];
        foreach ([$first, $second] as $person) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentQueueTaker::command(QueueKey::GuardianMissing, $minor->public_id, $person->public_id, $gate)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $takers[] = [$process, $pipes];
        }
        foreach ($takers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A taker did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($takers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A taker failed: {$outcome} {$errors}");
            $outcomes[] = $outcome;
            $this->assertSame('', $errors);
        }
        sort($outcomes);

        $this->assertSame(['taken', 'takenByAnother'], $outcomes);
        $takers = DB::table('queue_item_takes')->where('queue_key', QueueKey::GuardianMissing->value)->where('record_reference', $minor->public_id)->pluck('person_id')->all();
        $this->assertCount(1, $takers);
        $this->assertContains((int) $takers[0], [$first->id, $second->id]);
    }
}
