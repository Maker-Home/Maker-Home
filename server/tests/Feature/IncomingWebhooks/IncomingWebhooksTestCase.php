<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The base of the incoming webhooks tests: a scripted plugin of each test's own that receives calls,
 * enabled with a signing secret, and calls sent to it as its outside system sends them.
 */
abstract class IncomingWebhooksTestCase extends IntegrationsTestCase
{
    /** The signing secret each test's plugin is given. */
    protected const string SECRET = 'webhook-signing-secret';

    /** How many bytes of padding make a call's body large: more than one notification needs, well under any limit of the door. */
    protected const int LARGE_PADDING = 4096;

    /**
     * Send every call of the test from an address of its own, so the unproven calls one test makes, each
     * counted against its address as a refused credential, never reach another test's limit.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2:'.bin2hex(random_bytes(2)).'::'.bin2hex(random_bytes(2))]);
    }

    /**
     * A plugin of the test's own that receives calls, in a state, with its signing secret set.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted plugin's manifest.
     * @param  PluginState  $state  Its state.
     */
    protected function receiver(array $changes = [], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        return $this->enable($this->placePlugin($changes), $state, ['signingSecret' => self::SECRET]);
    }

    /**
     * Send a call signed with the plugin's secret.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<string, mixed>  $data  The body's fields.
     * @return TestResponse<Response>
     */
    protected function signed(InstalledPlugin $plugin, array $data): TestResponse
    {
        $body = (string) json_encode($data);

        return $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)]);
    }

    /**
     * The plugin's stored calls, in the order they arrived.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<\stdClass>
     */
    protected function rows(InstalledPlugin $plugin): array
    {
        return array_values(DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->orderBy('id')->get()->all());
    }

    /**
     * What is kept of a stored call's body, decrypted; null when nothing is kept.
     *
     * @param  \stdClass  $row  The row, as {@see rows()} reads it.
     */
    protected function keptBody(\stdClass $row): ?string
    {
        return $row->kept_body === null ? null : $this->app->make(Keyring::class)->decrypt(IncomingWebhookRows::purpose(), (string) $row->kept_body);
    }

    /**
     * The form a record's key is stored and queued in.
     *
     * @param  string  $pluginKey  The record's key, as the plugin names it.
     */
    protected function recordKey(string $pluginKey): string
    {
        return $this->app->make(IncomingWebhookRows::class)->recordKeyOf($pluginKey);
    }

    /**
     * Work the plugin's jobs that are due at the test's time, as a queue worker takes them: each job
     * whose time has come, once, in the order they were pushed; a job pushed for later stays.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return int How many jobs were worked.
     */
    protected function workDueCalls(InstalledPlugin $plugin): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = is_array($payload) && is_array($payload['data'] ?? null) && is_string($payload['data']['command'] ?? null) ? unserialize($payload['data']['command']) : null;
            if (! $command instanceof WorkIncomingWebhooks || $command->pluginId !== $plugin->id->value) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$command, 'handle']));
            $worked++;
        }

        return $worked;
    }

    /**
     * When the plugin's jobs are next available, the soonest first.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<int> Each job's moment, in seconds since the epoch.
     */
    protected function jobTimes(InstalledPlugin $plugin): array
    {
        return array_values(array_map('intval', DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->orderBy('available_at')->pluck('available_at')->all()));
    }
}
