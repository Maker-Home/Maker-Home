<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PluginAction;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Catalogue\Permission;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Integrations\FakePagePlugin;

/**
 * The operation invokePluginAction: a press of a plugin's action reaches the plugin only under the
 * operation's permission, the action's own and a standing reauthentication, for an action the caller is
 * shown and the plugin offers, with every value of its form checked by its field's type, and answers the
 * plugin's sentence with its page (INT-6, SEC-17, SEC-25, SEC-59, SEC-65, API-4).
 */
final class InvokePluginActionTest extends PluginPageTestCase
{
    /** What an admin who may use a plugin's actions and change its settings holds. */
    private const array ADMIN = [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit, Permission::SystemPluginInvoke];

    /** Values of every field of the fake's form that it takes. */
    private const array VALUES = ['note' => 'Thanks', 'copies' => 2, 'share' => 0.5, 'urgent' => true, 'link' => 'https://books.example.org/invoices/42', 'pin' => '1234'];

    public function test_an_action_the_caller_may_use_reaches_the_plugin_and_answers_its_sentence_and_its_page(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'syncNow']);

        $response->assertStatus(200)->assertJsonPath('message', 'Did syncNow.')->assertJsonPath('plugin.id', $plugin->id->value)
            ->assertJsonPath('plugin.sections.3.key', 'tools');
        $this->assertSame(['syncNow'], array_map(static fn (object $call): string => $call->action, $this->script->pressed[$plugin->name()]));
        $this->assertSame([], $this->script->pressed[$plugin->name()][0]->values);
    }

    public function test_the_operation_asks_its_own_permission(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit]);

        $response = $this->press($plugin, $as, ['action' => 'syncNow']);

        $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.plugin.invoke');
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_an_action_asks_the_permission_it_names_and_is_refused_naming_it_without(): void
    {
        $plugin = $this->pagePlugin();
        [, $without] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginInvoke]);
        [, $with] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginInvoke, Permission::SystemImportRunView]);

        $refused = $this->press($plugin, $without, ['action' => 'syncNow']);
        $named = $this->press($plugin, $without, ['action' => 'refused']);
        $held = $this->press($plugin, $with, ['action' => 'refused']);

        $refused->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.pluginSetting.edit');
        $named->assertStatus(403)->assertJsonPath('error.permission', 'system.importRun.view');
        $held->assertStatus(422)->assertJsonPath('error.code', 'actionRefused')->assertJsonPath('error.message', FakePagePlugin::REFUSED);
        $this->assertCount(1, $this->script->pressed[$plugin->name()], 'Only the press whose permission was held reached the plugin.');
    }

    public function test_an_action_of_a_section_the_caller_is_not_shown_and_an_action_of_no_key_are_refused_on_the_action(): void
    {
        $plugin = $this->pagePlugin(static fn (): array => [
            new PluginActions('runs', [new PluginAction('startRun', 'Start a run', Permission::SystemPluginInvoke)], permission: Permission::SystemImportRunView),
        ]);
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $hidden = $this->press($plugin, $as, ['action' => 'startRun']);
        $none = $this->press($plugin, $as, ['action' => 'noSuchAction']);

        $hidden->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.action', 'This plugin offers no such action.');
        $none->assertStatus(400)->assertJsonPath('error.fields.action', 'This plugin offers no such action.');
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_an_action_the_plugin_does_not_offer_now_is_refused_in_its_words_and_never_reaches_it(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'archive']);

        $response->assertStatus(422)->assertJsonPath('error.code', 'actionRefused')->assertJsonPath('error.message', 'Nothing to archive yet.');
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_a_forms_values_reach_the_plugin_each_of_its_fields_type_and_a_choice_as_the_fields_own(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'sendInvoice', 'values' => self::VALUES, 'picks' => ['account' => ['id' => 'acct-2', 'name' => 'Sent name']]]);

        $response->assertStatus(200)->assertJsonPath('message', 'Did sendInvoice.');
        $values = $this->script->pressed[$plugin->name()][0]->values;
        $plain = [...$values, 'account' => null];
        ksort($plain);
        $sent = [...self::VALUES, 'account' => null];
        ksort($sent);
        $this->assertSame($sent, $plain);
        $this->assertEquals(new SettingChoice('acct-2', 'Savings'), $values['account'], 'A choice is the one the field declares, by its id.');
        $this->assertStringNotContainsString('1234', (string) $response->getContent(), 'A secret field is never answered back.');
    }

    public function test_a_value_of_another_type_is_refused_on_its_field_and_never_reaches_the_plugin(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'sendInvoice', 'values' => ['note' => str_repeat('x', 1001), 'copies' => 'two', 'share' => 'half', 'urgent' => 'yes', 'link' => 7]]);

        $response->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', [
                'values.note' => 'This is longer than 1000 characters.',
                'values.copies' => 'This field is of the type integer.',
                'values.share' => 'This field is of the type number.',
                'values.urgent' => 'This field is of the type boolean.',
                'values.link' => 'This field is of the type url.',
            ]);
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_a_needed_field_left_out_a_choice_not_among_the_fields_and_a_field_the_form_does_not_declare_are_refused(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'sendInvoice', 'values' => ['extra' => 'x'], 'picks' => ['account' => ['id' => 'acct-9', 'name' => 'Elsewhere']]]);
        $noForm = $this->press($plugin, $as, ['action' => 'syncNow', 'values' => ['note' => 'x']]);

        $response->assertStatus(400)->assertJsonPath('error.fields', [
            'values.extra' => 'The form has no such field.',
            'values.note' => 'This field is needed.',
            'picks.account' => 'Choose one of the choices given.',
        ]);
        $noForm->assertStatus(400)->assertJsonPath('error.fields', ['values.note' => 'This action takes no values.']);
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_an_address_the_server_may_not_call_is_refused_on_its_field(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);

        $response = $this->press($plugin, $as, ['action' => 'sendInvoice', 'values' => [...self::VALUES, 'link' => 'https://10.0.0.5/invoices']]);

        $response->assertStatus(422)->assertJsonPath('error.code', 'addressRefused')->assertJsonPath('error.fields', ['values.link' => 'This address may not be called.']);
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_a_repeat_of_one_idempotency_key_reaches_the_plugin_once_and_is_answered_the_same(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);
        $key = 'press-'.self::idempotencyKey();

        $first = $this->press($plugin, $as, ['action' => 'syncNow'], $key);
        $repeat = $this->press($plugin, $as, ['action' => 'syncNow'], $key);

        $first->assertStatus(200);
        $this->assertSame($first->getContent(), $repeat->getContent());
        $this->assertCount(1, $this->script->pressed[$plugin->name()]);
    }

    public function test_a_press_asks_a_standing_reauthentication(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, self::ADMIN);
        $this->reauthentications->given = false;

        $response = $this->press($plugin, $as, ['action' => 'syncNow']);

        $response->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertArrayNotHasKey($plugin->name(), $this->script->pressed);
    }

    public function test_a_plugin_that_throws_is_answered_unavailable_and_its_fault_is_recorded_and_one_that_names_a_secret_is_a_fault(): void
    {
        $throws = $this->pagePlugin();
        $leaks = $this->pagePlugin();
        $this->script->misbehave($throws->name(), 'invoke', 'throw');
        $this->script->misbehave($leaks->name(), 'invoke', 'nonsense');
        [$personId, $as] = $this->reaching($throws, self::ADMIN);
        $this->permissions->authorize($personId, $leaks->id);

        $thrown = $this->press($throws, $as, ['action' => 'syncNow']);
        $leaked = $this->press($leaks, $as, ['action' => 'syncNow']);

        $thrown->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $leaked->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertStringNotContainsString(self::SECRET, (string) $leaked->getContent());
        $faults = DB::table('plugin_faults')->whereIn('plugin_id', [$throws->recordId, $leaks->recordId])->orderBy('id')->get(['type', 'action']);
        $this->assertSame([['threw', 'messageTransportInterface.invoke'], ['nonsense', 'messageTransportInterface.invoke']], $faults->map(static fn (object $fault): array => [$fault->type, $fault->action])->all());
    }

    /**
     * Press an action.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<string, string>  $as  Who presses it.
     * @param  array<string, mixed>  $body  The action and its values.
     * @param  ?string  $key  The idempotency key; a new one where null.
     * @return TestResponse<Response>
     */
    private function press(InstalledPlugin $plugin, array $as, array $body, ?string $key = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/invoke', $body, [...$as, 'Idempotency-Key' => $key ?? 'press-'.self::idempotencyKey()]);
    }
}
