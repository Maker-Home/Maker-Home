<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Enums\WorkingTable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Api\ConcurrentRenameCall;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\TestClock;

/**
 * A deadlock made on purpose (docs/design.md API-28): two writes, each in a process of its own through the whole
 * HTTP kernel, released together from a gate, take two rows in opposite order, each holding its first until the
 * other holds its own. The database ends one of them; the transaction step runs it again, and both succeed, each
 * written once with one audit entry and one kept answer. Held inside a nested transaction, the deadlock reaches the
 * step through Laravel's own deadlock exception and is run again the same way.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class WriteRunAgainRacesTest extends ApiTestCase
{
    public function test_two_writes_that_take_two_rows_in_opposite_order_both_succeed_and_one_is_run_twice(): void
    {
        $this->assertBothSucceedOnceRunAgain(false);
    }

    public function test_a_deadlock_inside_a_nested_transaction_is_run_again_the_same_way(): void
    {
        $this->assertBothSucceedOnceRunAgain(true);
    }

    /**
     * Send two renames that take two rows in opposite order, the second inside a nested transaction or not,
     * and find both done, one of them run twice, each written once.
     *
     * @param  bool  $nested  Whether each holds its second row inside a nested transaction.
     */
    private function assertBothSucceedOnceRunAgain(bool $nested): void
    {
        AuditTestTables::ensure();
        $first = $this->thing();
        $second = $this->thing();
        $label = bin2hex(random_bytes(4));
        $keys = ['run-again-a-'.$label, 'run-again-b-'.$label];
        $locks = ['test.runAgain:a-'.$label, 'test.runAgain:b-'.$label];

        $responses = $this->together([
            ['thing' => (string) $first->getAttribute('public_id'), 'second' => (int) $second->getKey(), 'name' => 'first-'.$label, 'key' => $keys[0], 'mine' => $locks[0], 'partner' => $locks[1], 'nested' => $nested],
            ['thing' => (string) $second->getAttribute('public_id'), 'second' => (int) $first->getKey(), 'name' => 'second-'.$label, 'key' => $keys[1], 'mine' => $locks[1], 'partner' => $locks[0], 'nested' => $nested],
        ]);

        $this->assertSame(['200', '200'], array_map(static fn (array $answer): string => $answer[0], $responses), implode(' | ', array_map(static fn (array $answer): string => implode(' ', $answer), $responses)));
        $runs = array_map(static fn (array $answer): string => $answer[1], $responses);
        sort($runs);
        $this->assertSame(['1', '2'], $runs, 'One of the two was run again.');
        $this->assertSame(['first-'.$label, 'second-'.$label], [Things::find((int) $first->getKey())->getAttribute('name'), Things::find((int) $second->getKey())->getAttribute('name')]);
        foreach ([$first, $second] as $thing) {
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->where('action', 'updated')->count(), 'One audit entry each.');
        }
        $this->assertSame(2, DB::table(WorkingTable::IdempotencyKeys->value)->whereIn('key', $keys)->count(), 'One kept answer each.');
    }

    /**
     * A thing of the audit tests, made as a service would make it.
     */
    private function thing(): AuditedThing
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'thing-'.bin2hex(random_bytes(4))])));
    }

    /**
     * Send the calls at once, each from a process of its own held at the gate until both are ready, and give what
     * each printed: its status, how many times the operation ran, and its body. Every process is ended and every
     * lock let go, whatever happens.
     *
     * @param  list<array{thing: string, second: int, name: string, key: string, mine: string, partner: string, nested: bool}>  $calls  The calls.
     * @return list<array{0: string, 1: string, 2: string}> In the order of the calls.
     */
    private function together(array $calls): array
    {
        $gate = 'test.gate:runAgain-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        $responses = [];
        try {
            foreach ($calls as $call) {
                $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentRenameCall::command([...$call, 'gate' => $gate]))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
                $this->assertIsResource($process);
                $started[] = [$process, $pipes];
            }
            foreach ($started as [, $pipes]) {
                $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
            }
            $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
            foreach ($started as $index => [$process, $pipes]) {
                $answer = (string) stream_get_contents($pipes[1]);
                $errors = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                unset($started[$index]);
                $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
                $this->assertSame('', $errors);
                $parts = explode(' ', $answer, 3);
                $responses[] = [$parts[0], $parts[1] ?? '', $parts[2] ?? ''];
            }
        } finally {
            $gatekeeper->exec('SELECT pg_advisory_unlock_all()');
            $gatekeeper = null;
            foreach ($started as [$process, $pipes]) {
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_terminate($process);
                proc_close($process);
            }
        }

        return $responses;
    }
}
