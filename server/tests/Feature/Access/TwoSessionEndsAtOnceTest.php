<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\HookName;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Audit\MigrationWindow;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ConcurrentAccessCheck;
use Tests\Support\Access\ConcurrentEndedSessionsRun;

/**
 * A tool session's end announced once when two of the ways to announce it meet, each in a process of its
 * own, released together from a gate (docs/design.md ACC-9, section 6.3): two runs at once of the job that
 * announces the sessions past their limit announce each end once; the job beside a reader's late end of a
 * session past its limit announces it once; a scan off beside a reader's end of one session announces one
 * end; and at the limit, where the check's moment and the job's are two readings of the clock, the job
 * with its clock a second past the limit beside a scan off, a tool retired or a key revoked over several
 * sessions announces each end once, with its true reason, and neither waits on the other. The sessions are
 * opened in the past on the test's clock, so the other processes, on the real clock, find them past their
 * limit, or close to it.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoSessionEndsAtOnceTest extends ToolSessionsTestCase
{
    public function test_two_runs_of_the_job_at_once_announce_each_end_once(): void
    {
        $ids = [];
        $this->travelTo(CarbonImmutable::now()->subMinutes(30));
        foreach ([$this->readerAt($this->tool(['sessionSeconds' => 600])), $this->readerAt($this->tool(['sessionSeconds' => 600]))] as $reader) {
            $ids[] = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        }
        $this->travelBack();

        $gate = self::gate();
        $outcomes = $this->together($gate, [ConcurrentEndedSessionsRun::command($gate), ConcurrentEndedSessionsRun::command($gate)]);

        $this->assertSame(2, array_sum(array_map(static fn (string $outcome): int => (int) $outcome, $outcomes)), 'The two runs announced two ends between them.');
        foreach ($ids as $id) {
            $this->assertSame(1, $this->endsAnnounced($id));
        }
    }

    public function test_the_job_beside_a_readers_late_end_announces_the_end_once(): void
    {
        $this->travelTo(CarbonImmutable::now()->subMinutes(30));
        $reader = $this->readerAt($this->tool(['sessionSeconds' => 600]));
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->travelBack();

        $gate = self::gate();
        $this->together($gate, [
            ConcurrentEndedSessionsRun::command($gate),
            ConcurrentAccessCheck::command(['code' => '', 'key' => $reader['key'], 'address' => $this->address, 'gate' => $gate, 'path' => '/api/v1/toolSessions/'.$id.'/end']),
        ]);

        $this->assertNotNull($this->storedSession($id)->ended_at, 'The reader\'s end is written.');
        $this->assertSame(1, $this->endsAnnounced($id));
    }

    public function test_a_scan_off_beside_a_readers_end_announces_one_end(): void
    {
        $reader = $this->readerAt($this->tool());
        $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT));
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');

        $gate = self::gate();
        $this->together($gate, [
            ConcurrentAccessCheck::command(['code' => $this->codeOf($person), 'key' => $reader['key'], 'address' => $this->address, 'gate' => $gate]),
            ConcurrentAccessCheck::command(['code' => '', 'key' => $reader['key'], 'address' => $this->address, 'gate' => $gate, 'path' => '/api/v1/toolSessions/'.$id.'/end']),
        ]);

        $this->assertSame(1, $this->endsAnnounced($id));
    }

    public function test_a_scan_off_at_the_limit_beside_the_job_a_second_past_it_announces_one_scan_off(): void
    {
        [$reader, $id, $limit] = $this->sessionNearItsLimit();
        $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT));
        $person = $this->stored(Person::class)->whereKey($this->storedSession($id)->person_id)->sole();

        $gate = self::gate();
        $this->together($gate, [
            ConcurrentAccessCheck::command(['code' => $this->codeOf($person), 'key' => $reader['key'], 'address' => $this->address, 'gate' => $gate]),
            ConcurrentEndedSessionsRun::command($gate, $limit->addSecond()->format('Y-m-d\TH:i:s.uP')),
        ]);

        $this->assertSame(['scannedOff'], $this->endReasonsAnnounced($id));
        $this->assertSame('scannedOff', $this->storedSession($id)->end_reason?->value);
    }

    public function test_a_tool_retired_at_the_limit_beside_the_job_a_second_past_it_announces_one_stop(): void
    {
        [$reader, $id, $limit] = $this->sessionNearItsLimit();
        $tool = $this->stored(Tool::class)->whereKey($this->storedSession($id)->tool_id)->sole();
        $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('hardware')->where('public_id', $reader['id'])->update(['tool_id' => null]));

        $gate = self::gate();
        $this->together($gate, [
            ConcurrentEndedSessionsRun::stopAt($gate, $tool->public_id),
            ConcurrentEndedSessionsRun::command($gate, $limit->addSecond()->format('Y-m-d\TH:i:s.uP')),
        ]);

        $this->assertSame(['stopped'], $this->endReasonsAnnounced($id));
    }

    public function test_keys_revoked_over_several_sessions_at_the_limit_beside_the_job_announce_each_stop_once(): void
    {
        $sessions = [];
        $keys = [];
        $limits = [];
        for ($i = 0; $i < 3; $i++) {
            [$reader, $id, $limit] = $this->sessionNearItsLimit();
            $sessions[] = $id;
            $piece = $this->stored(Hardware::class)->where('public_id', $reader['id'])->sole();
            $keys[] = (int) $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->value('id');
            $limits[] = $limit;
        }
        $latest = max($limits);

        $gate = self::gate();
        $this->together($gate, [
            ConcurrentEndedSessionsRun::stopOpenedBy($gate, $keys),
            ConcurrentEndedSessionsRun::command($gate, $latest->addSecond()->format('Y-m-d\TH:i:s.uP')),
        ]);

        foreach ($sessions as $id) {
            $this->assertSame(['stopped'], $this->endReasonsAnnounced($id));
        }
    }

    /**
     * A session opened at a reader of a tool of its own, on the test's clock moved back, so that on the real
     * clock its limit comes twenty seconds from now.
     *
     * @return array{0: array{id: string, key: string, headers: array<string, string>}, 1: string, 2: CarbonImmutable} The reader, the session's id and its limit.
     */
    private function sessionNearItsLimit(): array
    {
        $this->travelBack();
        $this->travelTo(CarbonImmutable::now()->subSeconds(40));
        $reader = $this->readerAt($this->tool(['sessionSeconds' => 60]));
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->travelBack();

        return [$reader, $id, CarbonImmutable::instance($this->storedSession($id)->ends_by)];
    }

    /**
     * The reasons each announcement of a session's end gave, in order.
     *
     * @param  string  $id  The session's public id.
     * @return list<mixed>
     */
    private function endReasonsAnnounced(string $id): array
    {
        return array_values(array_map(static fn (mixed $facts): mixed => (json_decode(is_string($facts) ? $facts : '', true) ?? [])['endReason'] ?? null, DB::table('hook_outbox')->where('name', HookName::SessionEnded->value)->where('ids->toolSessionId', $id)->orderBy('id')->pluck('facts')->all()));
    }

    /**
     * How many times a session's end was announced.
     *
     * @param  string  $id  The session's public id.
     */
    private function endsAnnounced(string $id): int
    {
        return DB::table('hook_outbox')->where('name', HookName::SessionEnded->value)->where('ids->toolSessionId', $id)->count();
    }

    /**
     * A new gate's name, for the processes of one test.
     */
    private static function gate(): string
    {
        return 'test.gate:toolSessionEnd-'.bin2hex(random_bytes(4));
    }

    /**
     * Start some processes at once, released from one gate, and read what each printed.
     *
     * @param  string  $gate  The gate every one of them waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed after it was ready, in the order given.
     */
    private function together(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $runs = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $runs[] = [$process, $pipes];
        }
        foreach ($runs as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($runs as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
