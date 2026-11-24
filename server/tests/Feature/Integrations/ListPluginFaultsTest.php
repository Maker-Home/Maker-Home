<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;

/**
 * The operation listPluginFaults (docs/design.md INT-11, ADM-4): each time a plugin threw, timed out
 * or answered nonsense, the newest first, with the request it happened in; another person's plugin is
 * answered as one that does not exist.
 */
final class ListPluginFaultsTest extends IntegrationsTestCase
{
    public function test_a_plugins_faults_are_listed_the_newest_first_and_counted_on_the_plugin(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->plugin($name);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);
        $this->script->misbehave($name, 'selfTest', 'throw');
        $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $as)->assertStatus(200);
        $this->script->misbehave($name, 'selfTest', 'nonsenseValue');
        $test = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $as)->assertStatus(200);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/faults', headers: $as);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null)->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.type', 'nonsense')->assertJsonPath('items.1.type', 'threw')
            ->assertJsonPath('items.0.action', 'messageTransportInterface.selfTest')
            ->assertJsonPath('items.0.summary', 'A value it answered breaks its contract.')
            ->assertJsonPath('items.1.action', 'messageTransportInterface.selfTest')
            ->assertJsonPath('items.0.requestId', $test->headers->get('MH-Request-Id'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as)->assertJsonPath('sections.0.settings.recentFaultCount', 2);
    }

    public function test_another_persons_plugin_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        [, $other] = $this->person([Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/faults', headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/faults?type=threw', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }
}
