<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Access\ToolSession;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ConcurrentAccessCheck;

/**
 * Two calls at one tool at the same moment, each in a process of its own, released together from a gate
 * (docs/design.md ACC-9, P5): two people's scans at a free tool open one session, and the other is refused
 * `inUse`, since each takes the tool's row in turn; and a scan off and a reader's end of one session at once
 * end it once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoScansAtOneToolTest extends ToolSessionsTestCase
{
    public function test_two_peoples_scans_at_a_free_tool_at_once_open_one_session_and_the_other_is_in_use(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $this->storeWaiver();
        $codes = [$this->codeOf($this->states->inGoodStanding()), $this->codeOf($this->states->inGoodStanding())];

        $answers = $this->together(array_map(fn (string $code): array => ['code' => $code, 'key' => $reader['key'], 'address' => $this->address], $codes));

        $reasons = array_map(static fn (array $answer): string => (string) $answer['reason'], $answers);
        sort($reasons);
        $this->assertSame(['', 'inUse'], $reasons);
        $this->assertSame(1, $this->stored(ToolSession::class)->where('tool_id', $this->toolOf($tool)->id)->count());
    }

    public function test_a_scan_off_and_a_readers_end_of_one_session_at_once_end_it_once(): void
    {
        $reader = $this->readerAt($this->tool());
        $this->storeWaiver();
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');

        $this->together([
            ['code' => $this->codeOf($person), 'key' => $reader['key'], 'address' => $this->address],
            ['code' => '', 'key' => $reader['key'], 'address' => $this->address, 'path' => '/api/v1/toolSessions/'.$id.'/end'],
        ]);

        $session = $this->storedSession($id);
        $this->assertContains($session->end_reason, [ToolSessionEndReason::ScannedOff, ToolSessionEndReason::Done]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'toolSession')->where('record_public_id', $id)->where('action', 'updated')->count(), 'Its end is written once.');
    }

    /**
     * Name the test's waiver in the stored settings, which the other processes read.
     */
    private function storeWaiver(): void
    {
        $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT));
    }

    /**
     * Send some calls from processes of their own at once, released from one gate.
     *
     * @param  list<array{code: string, key: string, address: string, path?: string}>  $calls  The calls.
     * @return list<array<string, mixed>> Each answer's body, read as JSON; an empty one for none.
     */
    private function together(array $calls): array
    {
        $gate = 'test.gate:toolSession-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $senders = [];
        foreach ($calls as $call) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentAccessCheck::command([...$call, 'gate' => $gate])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $senders[] = [$process, $pipes];
        }
        foreach ($senders as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A sender did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($senders as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A sender failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            [$status, $body] = explode(' ', $answer, 2) + [1 => ''];
            $this->assertContains($status, ['200', '204'], $answer);
            $decoded = $body === '' ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $answers[] = $decoded;
        }

        return $answers;
    }
}
