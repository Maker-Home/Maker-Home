<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * The hook `plugin.changed` (docs/design.md SEC-59, D127, NTF-5, INT-6, INT-15): every change an admin
 * makes to a plugin is announced in its own transaction, saying whether the change installed it and
 * whether its keys changed, and never carrying a setting's value.
 */
final class PluginChangedHookTest extends IntegrationsTestCase
{
    public function test_the_first_change_installs_the_plugin_and_a_secret_given_is_a_change_of_its_keys(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $plugin->id);
        $secret = 'hook-secret-'.$this->ids->next()->value;

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['signingSecret' => $secret, 'fromName' => 'Front desk']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => 'Back desk']], $as)->assertStatus(200);

        $hooks = $this->hooksOf($plugin->id);
        $this->assertCount(2, $hooks);
        $this->assertSame(['settings'], $hooks[0]['changedFields']);
        $this->assertSame(['capability' => 'messageTransportInterface', 'installed' => true, 'keysChanged' => true, 'state' => 'off'], $hooks[0]['facts']);
        $this->assertSame(['capability' => 'messageTransportInterface', 'installed' => false, 'keysChanged' => false, 'state' => 'off'], $hooks[1]['facts']);
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('hook_outbox')->whereJsonContains('ids->pluginId', $plugin->id->value)->get()));
        $this->assertStringNotContainsString('Front desk', (string) json_encode(DB::table('hook_outbox')->whereJsonContains('ids->pluginId', $plugin->id->value)->get()));
    }

    public function test_enabling_and_switching_off_are_each_announced_with_the_state_now(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);

        $hooks = $this->hooksOf($plugin->id);
        $this->assertSame([['state'], ['state']], array_column($hooks, 'changedFields'));
        $this->assertSame([['inUse', true], ['off', false]], array_map(static fn (array $hook): array => [$hook['facts']['state'], $hook['facts']['installed']], $hooks));
    }

    public function test_a_save_or_a_state_that_changes_nothing_announces_nothing(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest, Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $plugin->id);
        $secret = 'same-secret-'.$this->ids->next()->value;
        $settings = ['settings' => ['signingSecret' => $secret, 'fromName' => 'Front desk']];
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', $settings, $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);
        $before = $this->hooksOf($plugin->id);
        $entries = DB::table('audit_entries')->where('record_public_id', $plugin->id->value)->count();

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', $settings, $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['endpoint' => null]], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);

        $this->assertSame($before, $this->hooksOf($plugin->id), 'The same secret sent again is no change of keys, and a value taken away that was never set is no change.');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $plugin->id->value)->count());
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => 'Back desk', 'signingSecret' => $secret]], $as)->assertStatus(200);
        $last = $this->hooksOf($plugin->id);
        $this->assertCount(count($before) + 1, $last);
        $this->assertSame(false, $last[count($last) - 1]['facts']['keysChanged'], 'Only the ordinary setting was written.');
    }

    public function test_a_refused_change_announces_nothing(): void
    {
        $plugin = $this->plugin($this->placePlugin(['contractVersion' => '9']));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest, Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(422);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['retries' => 'often']], $as)->assertStatus(400);

        $this->assertSame([], $this->hooksOf($plugin->id));
    }

    /**
     * The hooks announced about a plugin, oldest first, each as its changed fields and its facts in name order.
     *
     * @param  PublicId  $pluginId  The plugin.
     * @return list<array{changedFields: list<string>, facts: array<string, mixed>}>
     */
    private function hooksOf(PublicId $pluginId): array
    {
        $hooks = [];
        foreach (DB::table('hook_outbox')->where('name', 'plugin.changed')->whereJsonContains('ids->pluginId', $pluginId->value)->orderBy('id')->get() as $row) {
            /** @var list<string> $changed */
            $changed = json_decode((string) $row->changed_fields, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $facts */
            $facts = json_decode((string) $row->facts, true, 512, JSON_THROW_ON_ERROR);
            ksort($facts);
            $hooks[] = ['changedFields' => $changed, 'facts' => $facts];
        }

        return $hooks;
    }
}
