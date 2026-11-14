<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Integrations\PluginState;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Notifications\NotificationSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ConcurrentPluginWork;

/**
 * Naming a transport for email and winding that transport down, released together by two admins
 * (docs/design.md INT-13, INT-15, R213): each runs in a process of its own, released from one gate. The
 * save of the setting takes the lock every change of a plugin's state holds before its check, and the
 * wind down reads the setting as stored under it, so one of the two is refused and the setting never
 * names a transport that takes on nothing new. Neither is answered with a database error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class NamedAndWoundDownTogetherTest extends NotificationsTestCase
{
    public function test_naming_a_transport_and_winding_it_down_at_once_never_leave_the_setting_naming_one_wound_down(): void
    {
        $named = $this->transport(['carriesEmail']);
        $this->transport(['carriesEmail']);
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(NotificationSettings::EMAIL_TRANSPORT);
        $this->assertNotNull($declaration);
        $before = $store->view($declaration);
        $gate = 'test.gate:namedAndWoundDown-'.bin2hex(random_bytes(4));
        $folders = [$this->folders->root];
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $works = [];
        foreach ([
            ['work' => 'setting', 'gate' => $gate, 'folders' => $folders, 'pluginId' => $named->id->value, 'setting' => NotificationSettings::EMAIL_TRANSPORT, 'value' => $named->id->value],
            ['work' => 'state', 'gate' => $gate, 'folders' => $folders, 'pluginId' => $named->id->value, 'state' => PluginState::Closing->value],
        ] as $work) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPluginWork::command($work)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $works[] = [$process, $pipes];
        }
        foreach ($works as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An admin\'s change did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($works as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An admin's change failed: {$outcome} {$errors}");
            $outcomes[] = $outcome;
        }
        $stored = $this->app->make(StoredSettings::class)->storedText(NotificationSettings::EMAIL_TRANSPORT);
        $state = $this->plugin($named->name())->state;
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $before->isSet && is_string($before->value) ? $store->set($declaration, $before->value) : $store->unset($declaration)));

        $this->assertContains($outcomes, [['stored', 'stillDependedOn'], ['malformed', 'changed']], 'One goes first, and the other is refused.');
        $this->assertFalse($stored === $named->id->value && $state !== PluginState::InUse, 'The setting never names a transport that takes on nothing new.');
    }
}
