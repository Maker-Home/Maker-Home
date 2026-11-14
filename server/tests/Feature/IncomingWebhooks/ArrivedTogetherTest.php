<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IncomingWebhooks\ConcurrentDoor;
use Tests\Support\Integrations\ScriptedProvider;

/**
 * One call its sender sends twice at once (docs/design.md R205, OPS-13): the first arrival is stored and
 * not yet committed, holding its record's arrival lock, when the second reaches the door in a process of
 * its own. The second waits for the lock, finds the first stored once it commits, and is answered as
 * taken, so one row and one job stand, and nobody is answered with an error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ArrivedTogetherTest extends IncomingWebhooksTestCase
{
    /** How long the test waits, at most, for the second arrival to wait on the lock, in seconds. */
    private const float WAIT_SECONDS = 20.0;

    public function test_a_call_sent_again_while_its_first_arrival_is_being_stored_is_answered_as_taken_and_stored_once(): void
    {
        $provider = $this->receiver();
        $body = (string) json_encode(['record' => 'together', 'id' => 'together-1', 'senderId' => 'EvTOGETHER'.bin2hex(random_bytes(3))]);
        $headers = [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)];

        DB::beginTransaction();
        $this->sendCall($provider->id, $body, $headers)->assertStatus(204);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentDoor::command(['providerId' => $provider->id->value, 'body' => $body, 'headers' => $headers, 'address' => '2001:db8:2:7::'.bin2hex(random_bytes(2)), 'folders' => $this->folders->root])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The second arrival did not get ready.');
        $this->assertTrue($this->aLockIsWaitedFor(), 'The second arrival waits for its record\'s arrival lock.');
        DB::commit();
        $status = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The second arrival failed: {$errors}");
        $this->assertSame('204', $status);
        $this->assertCount(1, $this->rows($provider));
        $jobs = array_filter(DB::table('jobs')->pluck('payload')->all(), static function (string $payload) use ($provider): bool {
            $decoded = json_decode($payload, true);
            $command = is_array($decoded) && is_array($decoded['data'] ?? null) && is_string($decoded['data']['command'] ?? null) ? unserialize($decoded['data']['command']) : null;

            return $command instanceof WorkIncomingWebhooks && $command->providerId === $provider->id->value;
        });
        $this->assertCount(1, $jobs, 'One job, pushed by the first arrival.');
    }

    /**
     * Whether another connection waits for an advisory lock, asked until it does or the time is up.
     */
    private function aLockIsWaitedFor(): bool
    {
        $until = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $until) {
            if (DB::connection('otherWatch')->table('pg_locks')->where('locktype', 'advisory')->where('granted', false)->exists()) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otherWatch' => config('database.connections.'.config('database.default'))]);
    }
}
