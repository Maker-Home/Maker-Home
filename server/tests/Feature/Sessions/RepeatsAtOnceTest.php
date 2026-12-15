<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Sessions\SessionRegistration;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Sessions\ConcurrentSessionChange;
use Tests\Support\TestClock;

/**
 * One session repeated twice at once, each with a key of its own (docs/design.md EVT-15): each call runs in a
 * process of its own, released together from a gate, so the two truly meet on the real lock of the session's
 * row. One makes its sessions and keeps its rule on the run's first session; the other waits for it, finds the
 * session no longer the last of its run and is refused, making nothing.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RepeatsAtOnceTest extends SessionsTestCase
{
    public function test_one_event_repeated_twice_at_once_makes_one_set(): void
    {
        [, $as] = $this->admin();
        $session = $this->sessions->event('Run at once', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None], publish: false);
        $gate = 'test.gate:repeats-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ([2, 3] as $index => $count) {
            $call = ['path' => "/api/v1/sessions/{$session->public_id}/repeat", 'method' => 'POST', 'body' => ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], 'headers' => [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value], 'address' => '2001:db8:52:ff::'.dechex($index + 1), 'gate' => $gate];
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentSessionChange::command($call))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $statuses = [];
        $made = 0;
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $statuses[] = (int) $status;
            $decoded = json_decode($json, true);
            if ((int) $status === 201 && is_array($decoded)) {
                $made = count((array) ($decoded['items'] ?? []));
            }
            if ((int) $status === 400 && is_array($decoded)) {
                $this->assertSame(['recurrence' => 'This event has later events in its run. Repeat the last of them.'], $decoded['error']['fields'] ?? null);
            }
        }

        sort($statuses);
        $this->assertSame([201, 400], $statuses);
        $this->assertSame($made, DB::table('sessions')->where('first_of_run_session_id', $session->id)->count(), 'Only the set of the repeat that went first is made.');
        $this->assertStringEndsWith('COUNT='.($made + 1), (string) DB::table('sessions')->where('id', $session->id)->value('recurrence'));
    }
}
