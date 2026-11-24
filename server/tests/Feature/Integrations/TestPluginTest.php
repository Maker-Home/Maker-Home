<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * The operation testPlugin (docs/design.md ADM-4, INT-11): the plugin's own test with its settings as
 * saved, in any state; one that throws has not passed and its fault is recorded; a repeat with the same
 * idempotency key is answered with the first answer and runs nothing again.
 */
final class TestPluginTest extends IntegrationsTestCase
{
    public function test_the_plugins_own_test_runs_with_its_settings_as_saved_before_it_is_enabled(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest, Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $plugin->id);

        $before = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $as);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['signingSecret' => 'tested-secret']], $as)->assertStatus(200);
        $after = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $as);

        $before->assertStatus(200)->assertExactJson(['passed' => false, 'detail' => 'No signing secret is set.']);
        $after->assertStatus(200)->assertExactJson(['passed' => true, 'detail' => 'The signing secret is set.']);
        $this->assertSame('no-store', $after->headers->get('Cache-Control'));
        $this->assertSame('off', DB::table('plugins')->where('public_id', $plugin->id->value)->value('state'));
    }

    public function test_a_plugin_that_throws_has_not_passed_its_fault_is_recorded_and_a_repeat_runs_nothing_again(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->plugin($name);
        $this->script->misbehave($name, 'selfTest', 'throw');
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);
        $key = ['Idempotency-Key' => 'test-plugin-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: [...$as, ...$key]);
        $repeat = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: [...$as, ...$key]);

        $first->assertStatus(200)->assertJsonPath('passed', false);
        $this->assertSame($first->getContent(), $repeat->getContent());
        $this->assertStringNotContainsString('must not reach', (string) $first->getContent());
        $recordId = DB::table('plugins')->where('public_id', $plugin->id->value)->value('id');
        $this->assertSame(1, DB::table('plugin_faults')->where('plugin_id', $recordId)->count());
    }

    public function test_another_persons_plugin_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        [, $other] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', ['deep' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['deep']]]);
    }
}
