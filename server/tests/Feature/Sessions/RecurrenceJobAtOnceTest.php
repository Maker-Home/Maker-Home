<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Sessions\SessionRegistration;
use App\Jobs\Sessions\MakeRecurringSessions;
use App\Models\Sessions\Session;
use App\Support\Sessions\SessionSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Sessions\ConcurrentJob;
use Tests\Support\Sessions\ConcurrentSessionChange;
use Tests\Support\TestClock;

/**
 * The job that makes the next sessions of a recurrence that never ends, and a cancel of all sessions of the
 * same run, at once (docs/design.md EVT-15, API-28): both take the run's first session before anything else
 * of the run, so neither waits on the other reversed, and the job makes nothing once the cancel has ended
 * the rule. Each runs in a process of its own, and the test holds the run's first session until both wait for
 * it. The job runs with the days ahead as stored, so it may make more sessions than the test's own repeat.
 * Two runs of the job at once make each date once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RecurrenceJobAtOnceTest extends SessionsTestCase
{
    public function test_a_cancel_of_all_events_let_go_first_ends_the_rule_and_the_job_makes_nothing_after_it(): void
    {
        [$first, $cancel] = $this->dueRun('Never raced night', '2001:db8:59:ff::1');
        $before = $this->runCount($first);

        // The cancel waits first, so that it takes the run's first session first when it is let go.
        [$answers, $written] = $this->together($cancel, $first, true);

        $this->assertStringNotContainsString('deadlock', strtolower($written), 'Neither waits on the other reversed.');
        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written);
        $this->assertSame('200', explode(' ', $answers[0], 2)[0], 'The run is canceled.');
        $this->assertSame('0', trim($answers[1]), 'The job ends without a fault.');
        $this->assertSame($before, $this->runCount($first), 'Nothing is made after the cancel ends the rule.');
        $this->assertStringContainsString('UNTIL=', (string) $this->fresh($first)->recurrence);
        $this->assertSame(0, $this->comingLive($first));
    }

    public function test_the_job_let_go_first_makes_the_next_events_and_the_cancel_then_ends_whole(): void
    {
        [$first, $cancel] = $this->dueRun('Never raced first night', '2001:db8:59:ff::2');
        $before = $this->runCount($first);

        // The job waits first, so that it takes the run's first session first when it is let go.
        [$answers, $written] = $this->together($cancel, $first, false);

        $this->assertStringNotContainsString('deadlock', strtolower($written), 'Neither waits on the other reversed.');
        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written);
        $this->assertSame('0', trim($answers[1]), 'The job ends without a fault.');
        $this->assertGreaterThan($before, $this->runCount($first), 'The job makes the next events first.');
        $status = explode(' ', $answers[0], 2)[0];
        $this->assertContains($status, ['200', '412'], 'The cancel ends the run whole, or finds the run changed since its read.');
        if ($status === '200') {
            $this->assertSame(0, $this->comingLive($first), 'The cancel reaches the events the job made.');
        }

        $this->endRule($first);
    }

    public function test_two_runs_of_the_job_at_once_make_each_date_once(): void
    {
        [$first] = $this->dueRun('Never twice night', '2001:db8:59:ff::3');

        [$answers, $written] = $this->together(null, $first, true);

        $this->assertStringNotContainsString('deadlock', strtolower($written));
        $this->assertSame(['0', '0'], array_map(static fn (string $answer): string => trim($answer), $answers), 'Both runs end without a fault.');
        $starts = DB::table('sessions')->where('sessions.first_of_run_session_id', $first->id)->pluck('sessions.starts_at')->all();
        $this->assertGreaterThan(4, count($starts), 'The next events are made.');
        $this->assertSame(count($starts), count(array_unique($starts)), 'Each date is made once.');

        $this->endRule($first);
    }

    /**
     * A run that never ends, made by a weekly repeat through the API from two days on, with the clock moved
     * a week so its next session is due, and a cancel of all its sessions named from its second session.
     *
     * @param  string  $title  The first session's title.
     * @param  string  $url  The address the cancel comes from.
     * @return array{0: Session, 1: array{path: string, method: string, body: array<string, mixed>, headers: array<string, string>, address: string}}
     */
    private function dueRun(string $title, string $url): array
    {
        $this->settings->set(SessionSettings::RECURRENCE_DAYS_AHEAD, SessionSettings::FEWEST_RECURRENCE_DAYS_AHEAD);
        [, $as] = $this->admin();
        $first = $this->sessions->event($title, [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]);
        $made = (array) $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly']], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->travelTo(CarbonImmutable::now()->addDays(7));
        [, $as] = $this->admin();
        $path = '/api/v1/sessions/'.$made[0]['id'].'/cancel';
        $body = ['reason' => 'The room is closed.', 'range' => 'allSessions'];

        return [$this->fresh($first), ['path' => $path, 'method' => 'POST', 'body' => $body, 'headers' => $this->withTagOfWritten('POST', $path, $body, $as), 'address' => $url]];
    }

    /**
     * Send the cancel and run the job at once, each from a process of its own held at a gate until both are
     * ready, while the test holds the run's first session, which it lets go only once both wait for a lock;
     * and give what each printed and what the processes logged. What the test holds is let go whatever the
     * outcome.
     *
     * @param  ?array{path: string, method: string, body: array<string, mixed>, headers: array<string, string>, address: string}  $cancel  The cancel; null for a second run of the job in its place.
     * @param  Session  $held  The run's first session, whose row the test holds.
     * @param  bool  $cancelFirst  Whether the cancel is let through its gate first, and the job once it waits; else the job first.
     * @return array{0: list<string>, 1: string} What the cancel, or the second job, and the job printed, in that order, and the log.
     */
    private function together(?array $cancel, Session $held, bool $cancelFirst): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'recurrenceJobLog');
        $gates = ['cancel' => 'test.gate:recurrenceJob-'.bin2hex(random_bytes(4)), 'job' => 'test.gate:recurrenceJob-'.bin2hex(random_bytes(4))];
        $commands = [
            'cancel' => $cancel === null ? ConcurrentJob::command(MakeRecurringSessions::key(), $gates['cancel']) : ConcurrentSessionChange::command([...$cancel, 'gate' => $gates['cancel']]),
            'job' => ConcurrentJob::command(MakeRecurringSessions::key(), $gates['job']),
        ];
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
            foreach ($commands as $name => $command) {
                $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), [...getenv(), 'MH_LOG_WRITE' => 'file', 'MH_LOG_FILE' => $log]);
                $this->assertIsResource($process);
                $started[$name] = [$process, $pipes];
            }
            foreach ($started as [, $pipes]) {
                $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
            }
            foreach (($cancelFirst ? ['cancel', 'job'] : ['job', 'cancel']) as $index => $name) {
                $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gates[$name]]);
                $this->assertTrue($this->waitingFor($watcher, $index + 1), 'The calls did not come to wait.');
            }
            $gatekeeper->commit();
        } finally {
            if ($gatekeeper->inTransaction()) {
                $gatekeeper->rollBack();
            }
            $gatekeeper->query('SELECT pg_advisory_unlock_all()');
            foreach (['cancel', 'job'] as $name) {
                if (! isset($started[$name])) {
                    continue;
                }
                [$process, $pipes] = $started[$name];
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
     * Whether so many processes come to wait for a lock on a row, within half a minute.
     *
     * @param  \PDO  $watcher  A connection of the test's own.
     * @param  int  $waiting  How many.
     */
    private function waitingFor(\PDO $watcher, int $waiting): bool
    {
        $count = $watcher->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event <> 'advisory'");
        $deadline = microtime(true) + 30.0;
        do {
            $count->execute();
            if ((int) $count->fetchColumn() >= $waiting) {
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
     * How many sessions the run holds after its first.
     *
     * @param  Session  $first  The run's first session.
     */
    private function runCount(Session $first): int
    {
        return $this->stored(Session::class)->where('first_of_run_session_id', $first->id)->count();
    }

    /**
     * How many sessions of the run are not canceled and start after now.
     *
     * @param  Session  $first  The run's first session.
     */
    private function comingLive(Session $first): int
    {
        return DB::table('sessions')
            ->where('sessions.first_of_run_session_id', $first->id)->whereNull('sessions.canceled_at')
            ->where('sessions.starts_at', '>', CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.uP'))
            ->distinct()->count('sessions.id');
    }

    /**
     * End the run's rule where it still never ends, by a cancel of all its sessions, so the job passes it over
     * in later tests.
     *
     * @param  Session  $first  The run's first session.
     */
    private function endRule(Session $first): void
    {
        if (str_contains((string) $this->fresh($first)->recurrence, 'UNTIL=')) {
            return;
        }
        [, $as] = $this->admin();
        $live = $this->stored(Session::class)->where(static function (EloquentBuilder $run) use ($first): void {
            $run->whereKey($first->id)->orWhere('first_of_run_session_id', $first->id);
        })->whereNull('canceled_at')->orderByDesc('id')->firstOrFail();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$live->public_id.'/cancel', ['reason' => 'The test is over.', 'range' => 'allSessions'], $as)->assertStatus(200);
    }
}
