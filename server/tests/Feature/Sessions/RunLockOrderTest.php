<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\HookName;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Announcements\Announcement;
use App\Models\Sessions\Session;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Sessions\SessionDays;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Closures\ConcurrentClosureDeclaration;
use Tests\Support\FakeActorContext;
use Tests\Support\Sessions\ConcurrentSessionChange;
use Tests\Support\TestClock;

/**
 * Two writes that take two sessions of one run, sent at once (docs/design.md EVT-15, API-28): each takes the
 * run's first session before any other session of the run, so neither waits on the other reversed and neither
 * is run again. Each call runs in a process of its own, and the test holds the run's first session until both
 * wait for a lock, so the two meet holding what each took before it. Two moves of all sessions named from two
 * sessions of the run both end, one after the other, the second refused as changed since its read; a move of
 * all sessions and a repeat of the run's last session both end, one after the other, the repeat following the
 * times as moved; two cancels of all sessions named from two sessions of the run both end, one after the
 * other, the second refused as changed since its read, and each session is canceled once; a repeat of the
 * run's last session that waited on a cancel of all sessions is refused, and leaves the rule as the cancel ended it;
 * a closure that cancels two sessions of a run, with its announcement, and an edit of all sessions named from
 * the later of them both end, one after the other, each session canceled once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RunLockOrderTest extends SessionsTestCase
{
    public function test_two_moves_of_all_events_named_from_two_events_of_a_run_end_one_after_the_other(): void
    {
        $run = $this->runOf(3);
        $calls = [];
        foreach ([[$run[1], 1], [$run[2], 2]] as $index => [$session, $hours]) {
            $calls[] = $this->move($session, $hours, '2001:db8:55:ff::'.dechex($index + 1));
        }

        [$answers, $written] = $this->together($calls, $run[0], false);

        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'Neither write is run again.');
        $statuses = array_map(static fn (string $answer): int => (int) explode(' ', $answer, 2)[0], $answers);
        sort($statuses);
        $this->assertSame([200, 412], $statuses, 'The first moves the run; the second finds its event changed since its read.');
        $moved = str_starts_with($answers[0], '200 ') ? 1 : 2;
        $this->assertSame($moved, (int) round(($this->firstStart($run[0])->getTimestamp() - $this->at(2)->getTimestamp()) / 3600), 'The run is moved once, by the one that ended first.');
    }

    public function test_two_cancels_of_all_events_named_from_two_events_of_a_run_end_one_after_the_other(): void
    {
        $run = $this->runOf(3);
        [, $as] = $this->admin();
        $calls = [];
        foreach ([$run[1], $run[2]] as $index => $session) {
            $path = '/api/v1/sessions/'.$session->public_id.'/cancel';
            $body = ['reason' => 'The room is closed.', 'range' => 'allSessions'];
            $calls[] = ['path' => $path, 'method' => 'POST', 'body' => $body, 'headers' => $this->withTagOfWritten('POST', $path, $body, $as), 'address' => '2001:db8:57:ff::'.dechex($index + 1)];
        }

        [$answers, $written] = $this->together($calls, $run[0], false);

        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'Neither write is run again.');
        $statuses = array_map(static fn (string $answer): int => (int) explode(' ', $answer, 2)[0], $answers);
        sort($statuses);
        $this->assertSame([200, 412], $statuses, 'The first cancels the run; the second finds its event changed since its read.');
        foreach ($run as $session) {
            $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
            $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count(), 'Each event is canceled once.');
        }
    }

    public function test_a_move_of_all_events_and_a_repeat_of_the_run_s_last_event_end_one_after_the_other(): void
    {
        $run = $this->runOf(3);
        [, $as] = $this->admin();
        $repeat = ['path' => '/api/v1/sessions/'.$run[2]->public_id.'/repeat', 'method' => 'POST', 'body' => ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], 'headers' => [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value], 'address' => '2001:db8:56:ff::2'];

        // The move waits first, so that it takes the run's first session first when it is let go.
        [$answers, $written] = $this->together([$this->move($run[1], 1, '2001:db8:56:ff::1'), $repeat], $run[0], true);

        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'Neither write is run again.');
        $this->assertSame(['200', '201'], array_map(static fn (string $answer): string => explode(' ', $answer, 2)[0], $answers), 'The run is moved, then its last event repeated.');
        $made = $this->stored(Session::class)->where('first_of_run_session_id', $run[0]->id)->orderBy('id')->get()->all();
        $this->assertCount(3, $made);
        $this->assertSame($this->at(2)->modify('+1 hour')->getTimestamp(), $this->firstStart($run[0])->getTimestamp(), 'The run is moved once.');
        $this->assertSame($this->app->make(SessionDays::class)->movedByDays($this->firstStart($run[2]), 7)->getTimestamp(), $this->firstStart($made[2])->getTimestamp(), 'The repeat follows the last event as moved.');
    }

    public function test_a_repeat_of_the_run_s_last_event_that_waited_on_a_cancel_of_all_events_is_refused(): void
    {
        $run = $this->runOf(3);
        [, $as] = $this->admin();
        $path = '/api/v1/sessions/'.$run[1]->public_id.'/cancel';
        $body = ['reason' => 'The room is closed.', 'range' => 'allSessions'];
        $cancel = ['path' => $path, 'method' => 'POST', 'body' => $body, 'headers' => $this->withTagOfWritten('POST', $path, $body, $as), 'address' => '2001:db8:58:ff::1'];
        $repeat = ['path' => '/api/v1/sessions/'.$run[2]->public_id.'/repeat', 'method' => 'POST', 'body' => ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], 'headers' => [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value], 'address' => '2001:db8:58:ff::2'];

        // The cancel waits first, so that it takes the run's first session first when it is let go.
        [$answers, $written] = $this->together([$cancel, $repeat], $run[0], true);

        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'Neither write is run again.');
        $this->assertSame('200', explode(' ', $answers[0], 2)[0], 'The run is canceled.');
        $this->assertStringStartsWith('409 ', $answers[1]);
        $this->assertStringContainsString('sessionCanceled', $answers[1], 'The repeat finds its event canceled.');
        $this->assertSame(2, $this->stored(Session::class)->where('first_of_run_session_id', $run[0]->id)->count(), 'Nothing is repeated.');
        $kept = (string) $this->stored(Session::class)->whereKey($run[0]->id)->sole()->recurrence;
        $this->assertStringContainsString('UNTIL=', $kept, 'The rule keeps the end the cancel gave it.');
    }

    public function test_a_closure_naming_two_events_of_a_run_and_an_edit_of_all_events_named_from_the_later_end_one_after_the_other(): void
    {
        $run = $this->runOf(3);
        [$admin, $as] = $this->admin();
        $closure = ['closure' => [[$run[1]->public_id, $run[2]->public_id], (string) $admin->public_id]];
        $path = '/api/v1/sessions/'.$run[2]->public_id;
        $body = ['note' => 'Bring a jacket.', 'range' => 'allSessions'];
        $edit = ['path' => $path, 'method' => 'PATCH', 'body' => $body, 'headers' => $this->withTagOfWritten('PATCH', $path, $body, $as), 'address' => '2001:db8:59:ff::1'];

        // The test holds the earlier session, and the closure waits first, so that each has taken what it takes
        // before that session when they meet.
        [$answers, $written] = $this->together([$closure, $edit], $run[1], true);
        $this->retireAnnouncementOf($closure['closure'][0]);

        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'Neither write is run again.');
        $this->assertSame('declared', trim($answers[0]), 'The closure is declared.');
        $this->assertStringStartsWith('412 ', $answers[1], 'The edit finds its event changed since its read.');
        foreach ([$run[1], $run[2]] as $session) {
            $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count(), 'Each event is canceled once.');
        }
        $this->assertNull($this->stored(Session::class)->whereKey($run[0]->id)->sole()->note, 'The edit changes nothing.');
    }

    /**
     * Retire the announcement of a closure declared in a process of its own, found by the sessions it names, so
     * no other test of the run finds it current on a home.
     *
     * @param  list<string>  $sessionIds  The public ids of the sessions the closure names.
     */
    private function retireAnnouncementOf(array $sessionIds): void
    {
        $book = $this->app->make(AnnouncementRepository::class);
        $this->actors->actingAs(FakeActorContext::job('test:retireAnnouncements'), static function () use ($book, $sessionIds): bool {
            foreach ((new Announcement)->newQuery()->where('title', ConcurrentClosureDeclaration::title($sessionIds))->whereNull('retired_at')->get() as $announcement) {
                $book->retire($announcement);
            }

            return true;
        });
    }

    /**
     * A move of all sessions of a run named from one of them, some hours on.
     *
     * @param  Session  $session  The session named.
     * @param  int  $hours  How many hours on.
     * @param  string  $url  The address the call comes from.
     * @return array{path: string, method: string, body: array<string, mixed>, headers: array<string, string>, address: string}
     */
    private function move(Session $session, int $hours, string $url): array
    {
        [, $as] = $this->admin();
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $path = '/api/v1/sessions/'.$session->public_id;
        $body = [
            'startsAt' => self::iso($stored->starts_at->addHours($hours)), 'endsAt' => self::iso($stored->ends_at->addHours($hours)),
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'allSessions',
        ];

        return ['path' => $path, 'method' => 'PATCH', 'body' => $body, 'headers' => $this->withTagOfWritten('PATCH', $path, $body, $as), 'address' => $url];
    }

    /**
     * Send some calls at once, each from a process of its own held at a gate until all are ready, while the
     * test holds one session's row, which it lets go only once every call waits for a lock; and give what each
     * printed and what the processes logged. A call that names a closure declares it, by the sessions it
     * cancels and the admin who declares it, as {@see ConcurrentClosureDeclaration} does. What the test holds
     * is let go whatever the outcome.
     *
     * @param  list<array{path: string, method: string, body: array<string, mixed>, headers: array<string, string>, address: string}|array{closure: array{0: list<string>, 1: string}}>  $calls  The calls.
     * @param  Session  $held  The session whose row the test holds.
     * @param  bool  $inTurn  Whether each call is let through its gate only once those before it wait, so they wait in the order given.
     * @return array{0: list<string>, 1: string} What each call printed, in the order given, and the log.
     */
    private function together(array $calls, Session $held, bool $inTurn): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'runLockLog');
        $gates = array_map(static fn (): string => 'test.gate:runLock-'.bin2hex(random_bytes(4)), $calls);
        $gatekeeper = $this->connection();
        $watcher = $this->connection();
        $started = [];
        $answers = [];

        try {
            foreach ($gates as $gate) {
                $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
            }
            $gatekeeper->beginTransaction();
            $gatekeeper->prepare('SELECT id FROM sessions WHERE id = ? FOR UPDATE')->execute([$held->id]);
            foreach ($calls as $index => $call) {
                $code = isset($call['closure']) ? ConcurrentClosureDeclaration::command($call['closure'][0], $call['closure'][1], $gates[$index]) : ConcurrentSessionChange::command([...$call, 'gate' => $gates[$index]]);
                $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($code)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), [...getenv(), 'MH_LOG_WRITE' => 'file', 'MH_LOG_FILE' => $log]);
                $this->assertIsResource($process);
                $started[] = [$process, $pipes];
            }
            foreach ($started as [, $pipes]) {
                $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
            }
            foreach ($gates as $index => $gate) {
                $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
                if ($inTurn || $index === count($gates) - 1) {
                    $this->assertTrue($this->waitingFor($watcher, $index + 1), 'The calls did not come to wait.');
                }
            }
            $gatekeeper->commit();
        } finally {
            if ($gatekeeper->inTransaction()) {
                $gatekeeper->rollBack();
            }
            $gatekeeper->query('SELECT pg_advisory_unlock_all()');
            foreach ($started as [$process, $pipes]) {
                $answers[] = (string) stream_get_contents($pipes[1]).' '.(string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
            $written = (string) file_get_contents($log);
            unlink($log);
        }

        return [$answers, $written];
    }

    /**
     * Whether so many calls come to wait for a lock on a row, within half a minute.
     *
     * @param  \PDO  $watcher  A connection of the test's own.
     * @param  int  $calls  How many.
     */
    private function waitingFor(\PDO $watcher, int $calls): bool
    {
        $waiting = $watcher->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event <> 'advisory'");
        $deadline = microtime(true) + 30.0;
        do {
            $waiting->execute();
            if ((int) $waiting->fetchColumn() >= $calls) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * A connection of the test's own to the run's database.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * A run made by a weekly repeat through the API, published, from two days on, its first session first.
     *
     * @param  int  $count  How many sessions it holds, its first among them.
     * @return list<Session>
     */
    private function runOf(int $count): array
    {
        [, $as] = $this->admin();
        $first = $this->sessions->event('Run lock night', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [$this->fresh($first), ...$this->stored(Session::class)->where('first_of_run_session_id', $first->id)->orderBy('id')->get()->all()];
    }

    /**
     * When a session starts.
     *
     * @param  Session  $session  The session.
     */
    private function firstStart(Session $session): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) DB::table('sessions')->where('id', $session->id)->value('starts_at'));
    }
}
