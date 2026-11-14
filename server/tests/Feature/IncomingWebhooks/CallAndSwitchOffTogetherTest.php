<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Integrations\PluginState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ConcurrentPluginWork;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * A proven call and the switch-off of its plugin released together (docs/design.md INT-15, OPS-13, R213):
 * each runs in a process of its own, released from one gate, so the door's lock on storing calls and the
 * change of state's meet. Whichever goes first, no call is left waiting for a plugin that is off: the call
 * stored first holds the switch-off back, and a switch-off first leaves the call nowhere to be stored.
 * Neither is answered with a database error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class CallAndSwitchOffTogetherTest extends IncomingWebhooksTestCase
{
    public function test_a_call_and_a_switch_off_at_once_leave_no_call_waiting_for_a_plugin_that_is_off(): void
    {
        $plugin = $this->receiver();
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        $gate = 'test.gate:callAndSwitchOff-'.bin2hex(random_bytes(4));
        $body = (string) json_encode(['record' => 'together', 'id' => 'together-'.bin2hex(random_bytes(3))]);
        $folders = [$this->folders->root, base_path('tests/Support/Integrations/Plugins')];
        $gatekeeper = $this->gatekeeper();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $works = [];
        foreach ([
            ['work' => 'call', 'gate' => $gate, 'folders' => $folders, 'pluginId' => $plugin->id->value, 'body' => $body, 'headers' => [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)], 'address' => '2001:db8:2:8::'.bin2hex(random_bytes(2))],
            ['work' => 'state', 'gate' => $gate, 'folders' => $folders, 'pluginId' => $plugin->id->value, 'state' => PluginState::Off->value],
        ] as $work) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPluginWork::command($work)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $works[] = [$process, $pipes];
        }
        foreach ($works as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A piece of work did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($works as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A piece of work failed: {$outcome} {$errors}");
            $outcomes[] = $outcome;
        }
        [$call, $change] = $outcomes;

        $this->assertNotContains('databaseError', $outcomes);
        $state = $this->plugin($plugin->name())->state;
        $waiting = DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->where('state', 'waiting')->count();
        if ($state === PluginState::Off) {
            $this->assertSame(['changed', 0], [$change, $waiting], 'Switched off first: the call found nowhere to be stored.');
            $this->assertContains($call, ['404', '503']);
        } else {
            $this->assertSame(['204', 'stillDependedOn', 1], [$call, $change, $waiting], 'Stored first: the waiting call holds the switch-off back.');
        }
    }

    /**
     * A connection of the test's own that holds the gate.
     */
    private function gatekeeper(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
