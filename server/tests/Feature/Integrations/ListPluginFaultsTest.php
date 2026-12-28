<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Integrations\PluginScript;

/**
 * The operation listPluginFaults: each time a plugin threw, timed out or answered nonsense, the newest first, with the
 * request it happened in and the throw behind it (INT-11, ADM-4, LOG-3).
 */
final class ListPluginFaultsTest extends IntegrationsTestCase
{
    public function test_a_plugins_faults_are_listed_the_newest_first_and_counted_on_the_plugin(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->plugin($name);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);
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

    public function test_a_lost_connection_keeps_its_throw_its_cause_and_its_call_with_the_query_string_and_the_token_gone(): void
    {
        $fault = $this->faultOf('connectionLost')->assertJsonPath('items.0.type', 'timedOut')
            ->assertJsonPath('items.0.summary', 'Its call out could not connect or timed out.');

        $lines = explode("\n", (string) $fault->json('items.0.detail'));
        $this->assertSame([
            'Illuminate\Http\Client\ConnectionException: cURL error 56: Connection reset by peer (see https://curl.se/libcurl/c/libcurl-errors.html) for https://api.example.com/v1/contacts',
            'Caused by GuzzleHttp\Exception\ConnectException',
            'Call: GET https://api.example.com/v1/contacts',
            'Limit: 30 seconds',
        ], $lines);
        foreach (['person%40example.org', 'Email', 'tok_secret_value'] as $put) {
            $this->assertStringNotContainsString($put, (string) $fault->json('items.0.detail'), 'What the scripted address carried after its path is not kept.');
        }
    }

    public function test_a_plugins_own_time_out_keeps_its_message_and_the_limit(): void
    {
        $detail = (string) $this->faultOf('timedOut')->json('items.0.detail');

        $this->assertSame("App\Contracts\Capabilities\PluginTimedOut: The outside system did not answer the list within 27.0 seconds.\nLimit: 30 seconds", $detail);
    }

    public function test_an_answer_that_breaks_its_contract_keeps_the_plugins_own_words(): void
    {
        $detail = (string) $this->faultOf('nonsenseValue')->json('items.0.detail');

        $this->assertSame('App\Contracts\Capabilities\PluginNonsense: A value it answered breaks its contract.', explode("\n", $detail)[0]);
    }

    public function test_any_other_throw_keeps_its_class_and_message_behind_the_summary(): void
    {
        $fault = $this->faultOf('throw')->assertJsonPath('items.0.summary', 'It threw RuntimeException.');

        $this->assertSame('RuntimeException: The scripted plugin was told to throw.', explode("\n", (string) $fault->json('items.0.detail'))[0]);
    }

    public function test_a_call_past_its_limit_that_threw_nothing_has_no_detail(): void
    {
        $this->faultOf('slow')->assertJsonPath('items.0.type', 'timedOut')->assertJsonPath('items.0.detail', null);
    }

    /**
     * Make a plugin's self test misbehave once, and list its faults.
     *
     * @param  string  $how  How the self test misbehaves, as {@see PluginScript::misbehave()} takes it.
     * @return TestResponse<Response>
     */
    private function faultOf(string $how): TestResponse
    {
        $name = $this->placePlugin();
        $plugin = $this->plugin($name);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);
        $this->script->misbehave($name, 'selfTest', $how);
        $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/test', headers: $as)->assertStatus(200);

        return $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/faults', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
    }
}
