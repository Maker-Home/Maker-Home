<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Integrations\PluginState;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The base of the incoming webhooks tests: a scripted plugin of each test's own that receives calls,
 * enabled with a signing secret, and calls sent to it as its outside system sends them.
 */
abstract class IncomingWebhooksTestCase extends IntegrationsTestCase
{
    /** The signing secret each test's plugin is given. */
    protected const string SECRET = 'webhook-signing-secret';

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
}
