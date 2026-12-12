<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Enums\Catalogue\Permission;
use App\Services\Integrations\PluginStores;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\OAuthTestPlugin;

/**
 * Connecting a plugin by OAuth, and settings picked from its lists (docs/design.md INT-17): Connect
 * answers the company's address with a state of one use, tied to the plugin and the caller for ten
 * minutes and never skipped; finishing keeps the tokens as secrets and tells of a change of keys; a pick
 * and a map of picks are kept and shown with the core's entries; a list is read from the plugin.
 */
final class PluginConnectionTest extends IntegrationsTestCase
{
    public function test_connect_then_finish_keeps_the_tokens_and_tells_of_a_change_of_keys(): void
    {
        [$plugin, $as] = $this->connectable();
        $state = $this->startConnecting($plugin, $as);

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good', 'fields' => ['realmId' => '9130']], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.connected', true);

        $store = $this->app->make(PluginStores::class)->for((int) $this->recordId($plugin));
        $this->assertSame('refresh-1', $store->getSecret('refreshToken'));
        $this->assertSame('9130', $store->get('realmId'));
        $this->assertSame('https://frontend.example/plugins/back', $store->get('redirectUrl'));
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%refresh-1%')->count());
        $hook = DB::table('hook_outbox')->where('name', 'plugin.changed')->whereJsonContains('ids->pluginId', $plugin->value)->orderByDesc('id')->value('facts');
        $this->assertTrue(json_decode((string) $hook, true, 8, JSON_THROW_ON_ERROR)['keysChanged']);
    }

    public function test_a_state_is_of_one_use(): void
    {
        [$plugin, $as] = $this->connectable();
        $state = $this->startConnecting($plugin, $as);
        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $as)->assertStatus(200);

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'connectionStateRefused');
    }

    public function test_a_state_refused_by_the_company_is_used_all_the_same(): void
    {
        [$plugin, $as] = $this->connectable();
        $state = $this->startConnecting($plugin, $as);
        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'spent'], $as)->assertJsonPath('error.code', 'unavailable');

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'connectionStateRefused');
    }

    public function test_a_state_runs_out_after_ten_minutes(): void
    {
        [$plugin, $as] = $this->connectable();
        $state = $this->startConnecting($plugin, $as);
        $this->travel(601)->seconds();

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'connectionStateRefused');
    }

    public function test_a_state_is_tied_to_the_caller_and_the_plugin(): void
    {
        [$plugin, $as, $adminId] = $this->connectable();
        [$otherPlugin] = $this->connectable();
        $this->permissions->authorize($adminId, $otherPlugin);
        [$otherId, $other] = $this->person([Permission::SystemPluginConnect, Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($otherId, $plugin);
        $state = $this->startConnecting($plugin, $as);

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $other)
            ->assertStatus(422)->assertJsonPath('error.code', 'connectionStateRefused');
        $state = $this->startConnecting($plugin, $as);
        $this->callOperation('POST', $this->path($otherPlugin, 'finishConnection'), ['state' => $state, 'code' => 'good'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'connectionStateRefused');
    }

    public function test_a_finish_with_no_state_is_refused(): void
    {
        [$plugin, $as] = $this->connectable();

        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['code' => 'good'], $as)->assertStatus(400);
        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => 'made-up', 'code' => 'good'], $as)->assertStatus(422);
    }

    public function test_disconnect_forgets_the_tokens(): void
    {
        [$plugin, $as] = $this->connectable();
        $this->callOperation('POST', $this->path($plugin, 'finishConnection'), ['state' => $this->startConnecting($plugin, $as), 'code' => 'good'], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', $this->path($plugin, 'disconnect'), null, $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.connected', false);
        $this->assertNull($this->app->make(PluginStores::class)->for((int) $this->recordId($plugin))->getSecret('refreshToken'));
    }

    public function test_a_list_is_read_from_the_plugin_and_searched(): void
    {
        [$plugin, $as] = $this->connectable();

        $this->callOperation('GET', $this->path($plugin, 'settingChoices').'?list=accounts&search=clear', null, $as)
            ->assertStatus(200)->assertJsonPath('items', [['id' => '36', 'name' => 'Square Clearing']]);
        $this->callOperation('GET', $this->path($plugin, 'settingChoices').'?list=vendors', null, $as)
            ->assertStatus(404);
    }

    public function test_a_list_is_read_only_by_whoever_may_connect_the_plugin(): void
    {
        [$plugin] = $this->connectable();
        [$readerId, $reader] = $this->person([Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($readerId, $plugin);

        $this->callOperation('GET', $this->path($plugin, 'settingChoices').'?list=accounts', null, $reader)
            ->assertStatus(403)->assertJsonPath('error.permission', 'system.plugin.connect');
    }

    public function test_a_pick_and_a_map_of_picks_are_kept_and_shown_by_the_core_s_entries(): void
    {
        [$plugin, $as] = $this->connectable();

        $response = $this->callOperationFromRead('PATCH', $this->path($plugin, 'settings'), ['picks' => [
            'creditAccount' => ['id' => '35', 'name' => 'Checking'],
            'methodAccounts' => ['check' => ['account' => ['id' => '36', 'name' => 'Square Clearing'], 'postSales' => true], 'cash' => ['account' => null]],
        ]], $as);

        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $response->assertStatus(200)
            ->assertJsonPath('sections.0.settings.settings.1.choice', ['id' => '35', 'name' => 'Checking'])
            ->assertJsonPath('sections.0.settings.settings.1.list', 'accounts')
            ->assertJsonPath('sections.0.settings.settings.2.entries.0', ['key' => 'cash', 'name' => 'Cash', 'picks' => []])
            ->assertJsonPath('sections.0.settings.settings.2.entries.1.picks', [
                ['field' => 'account', 'choice' => ['id' => '36', 'name' => 'Square Clearing'], 'on' => null],
                ['field' => 'postSales', 'choice' => null, 'on' => true],
            ]);
        $this->callOperationFromRead('PATCH', $this->path($plugin, 'settings'), ['picks' => ['methodAccounts' => ['card' => ['account' => ['id' => '1', 'name' => 'x']]]]], $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['settings.methodAccounts' => 'There is no entry card to pick for.']);
        $this->callOperationFromRead('PATCH', $this->path($plugin, 'settings'), ['picks' => ['creditAccount' => ['id' => '35']]], $as)
            ->assertStatus(400);
    }

    /**
     * A plugin of the test's own that connects by OAuth, with a client id set, and a caller who may
     * connect it, see it and change its settings.
     *
     * @return array{0: PublicId, 1: array<string, string>, 2: PublicId} The plugin, the caller's header and the caller.
     */
    private function connectable(): array
    {
        $name = $this->placePlugin([
            'capability' => 'backupDestinationInterface',
            'contractVersion' => BackupDestinationInterface::VERSION,
            'class' => OAuthTestPlugin::class,
            'abilities' => ['connectsWithOAuth'],
            'settings' => [
                ['key' => 'clientId', 'type' => 'text', 'description' => 'The app\'s id.'],
                ['key' => 'creditAccount', 'type' => 'choice', 'list' => 'accounts', 'description' => 'The credit account.'],
                ['key' => 'methodAccounts', 'type' => 'choiceMap', 'entries' => 'paymentMethods', 'description' => 'Each method\'s account.', 'fields' => [
                    ['key' => 'account', 'type' => 'choice', 'list' => 'accounts', 'description' => 'Its account.'],
                    ['key' => 'postSales', 'type' => 'boolean', 'description' => 'Whether it posts.'],
                ]],
            ],
            'webhook' => null,
            'services' => [],
        ]);
        $plugin = $this->enable($name, settings: ['clientId' => 'app-1']);
        [$adminId, $as] = $this->person([Permission::SystemPluginConnect, Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);

        return [$plugin->id, $as, $adminId];
    }

    /**
     * Press Connect, and the state the company's address carries.
     *
     * @param  PublicId  $plugin  The plugin.
     * @param  array<string, string>  $as  The caller.
     */
    private function startConnecting(PublicId $plugin, array $as): string
    {
        $url = (string) $this->callOperation('POST', $this->path($plugin, 'connect'), ['returnAddress' => 'https://frontend.example/plugins/back'], $as)
            ->assertStatus(200)->json('address');
        $this->assertStringStartsWith(OAuthTestPlugin::AUTHORIZE.'?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('https://frontend.example/plugins/back', $query['redirect_uri'] ?? null);

        return is_string($query['state'] ?? null) ? $query['state'] : '';
    }

    /**
     * An operation's path on a plugin.
     *
     * @param  PublicId  $plugin  The plugin.
     * @param  string  $rest  What follows its id.
     */
    private function path(PublicId $plugin, string $rest): string
    {
        return '/api/v1/plugins/'.$plugin->value.'/'.$rest;
    }

    /**
     * A plugin's record key.
     *
     * @param  PublicId  $plugin  The plugin.
     */
    private function recordId(PublicId $plugin): ?int
    {
        $id = DB::table('plugins')->where('public_id', $plugin->value)->value('id');

        return $id === null ? null : (int) $id;
    }
}
