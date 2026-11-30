<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use Tests\ApiTestCase;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * The operation listPlugins (docs/design.md INT-2, ADM-4, R575, SEC-6): every plugin whose folder is in
 * place and of which the caller may be shown something, with its settings section as its manifest
 * describes it to a caller who may view plugins, in name order, by capability and state, a page at a
 * time; a secret is never in it, and nor are the lines a plugin says of itself.
 */
final class ListPluginsTest extends IntegrationsTestCase
{
    public function test_every_installed_plugin_is_listed_as_its_manifest_describes_it(): void
    {
        $name = $this->placePlugin(['abilities' => ['carriesEmail', 'reportsFacts']]);
        // Every earlier test's plugin that is on is listed from its record, and enough of them sort before
        // the tiny plugin to push it off the page: switched off, the page holds this test's and the tiny one.
        TestPluginFolders::switchOffTheGone($this->app->make(PluginFolders::class), $this->app->make(PluginRecords::class), $this->app->make(ActorContext::class));
        $this->enable($name, PluginState::InUse, ['signingSecret' => 'listed-secret-value', 'fromName' => 'The front desk']);
        [, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $response = $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('listed-secret-value', (string) $response->getContent());
        /** @var list<array<string, mixed>> $listed */
        $listed = (array) $response->json('items');
        $items = collect($listed);
        $this->assertContains('TinyEcho', $items->pluck('name')->all());
        $mine = $items->firstWhere('name', $name);
        $this->assertIsArray($mine);
        $this->assertSame(['messageTransportInterface', 1, 'settings'], [$mine['capability'], count($mine['sections']), $mine['sections'][0]['type']]);
        $section = $mine['sections'][0]['settings'];
        $this->assertSame([MessageTransportInterface::VERSION, 'inUse', ['carriesEmail', 'reportsFacts'], 'A key that can only send.', [], 0],
            [$section['interfaceVersion'], $section['state'], $section['abilities'], $section['leastAuthority'], $section['listensTo'], $section['recentFaultCount']]);
        $this->assertSame([
            ['key' => 'signingSecret', 'type' => 'text', 'description' => 'The secret calls are signed with.', 'secret' => true, 'isSet' => true, 'value' => null, 'changeable' => true],
            ['key' => 'fromName', 'type' => 'text', 'description' => 'Who messages come from.', 'secret' => false, 'isSet' => true, 'value' => 'The front desk', 'changeable' => true],
            ['key' => 'endpoint', 'type' => 'address', 'description' => 'Where it sends.', 'secret' => false, 'isSet' => false, 'value' => null, 'changeable' => true],
            ['key' => 'retries', 'type' => 'integer', 'description' => 'How often it tries.', 'secret' => false, 'isSet' => false, 'value' => null, 'changeable' => true],
        ], ApiTestCase::withoutTags($section['settings']));
        $this->assertStringEndsWith('/api/v1/plugins/'.$mine['id'].'/incomingWebhooks', (string) $section['incomingWebhookAddress']);
        $tiny = $items->firstWhere('name', 'TinyEcho');
        $this->assertIsArray($tiny);
        $this->assertArrayHasKey('incomingWebhookAddress', $tiny['sections'][0]['settings']);
        $this->assertNull($tiny['sections'][0]['settings']['incomingWebhookAddress'], 'A plugin that receives no calls has no address.');
    }

    public function test_the_list_is_filtered_by_state_and_capability_and_paged_in_name_order(): void
    {
        $first = $this->placePlugin();
        $second = $this->placePlugin();
        $this->enable($first);
        $this->enable($second, PluginState::Off);
        [, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $on = array_column((array) $this->callOperation('GET', '/api/v1/plugins?state=inUse&limit=200', headers: $as)->assertStatus(200)->json('items'), 'name');
        $off = array_column((array) $this->callOperation('GET', '/api/v1/plugins?state=off&limit=200', headers: $as)->assertStatus(200)->json('items'), 'name');
        $challenges = $this->callOperation('GET', '/api/v1/plugins?capability=challengeInterface', headers: $as)->assertStatus(200)->json('items');
        $page = $this->callOperation('GET', '/api/v1/plugins?limit=1', headers: $as)->assertStatus(200);
        $next = $this->callOperation('GET', '/api/v1/plugins?limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertContains($first, $on);
        $this->assertNotContains($second, $on);
        $this->assertContains($second, $off);
        $this->assertNotContains($first, $off);
        $this->callOperation('GET', '/api/v1/plugins?state=closing', headers: $as)->assertStatus(400);
        $this->assertSame([], $challenges);
        $this->assertCount(1, (array) $page->json('items'));
        $this->assertGreaterThan(0, strcmp((string) $next->json('items.0.name'), (string) $page->json('items.0.name')));
    }

    public function test_a_plugin_that_is_on_whose_files_are_missing_is_listed_from_its_record_until_it_is_disabled(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $folder = $this->folders->root.'/'.$plugin->name();
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $file) {
            unlink($folder.'/'.$file);
        }
        rmdir($folder);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable]);
        $this->permissions->reach($adminId, $plugin->id);

        $listed = collect((array) $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $as)->assertStatus(200)->json('items'))->firstWhere('id', $plugin->id->value);
        $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', headers: $as)->assertStatus(200);
        $after = collect((array) $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $as)->json('items'))->pluck('id')->all();

        $this->assertSame(['name' => $plugin->name(), 'capability' => null, 'sections' => [], 'filesMissing' => true], self::withoutTags(array_intersect_key((array) $listed, array_flip(['name', 'capability', 'sections', 'filesMissing']))));
        $this->assertNotContains($plugin->id->value, $after, 'Once it is off it has nothing to show.');
    }

    public function test_a_caller_who_may_be_shown_nothing_of_a_plugin_is_listed_none(): void
    {
        $this->enable($this->placePlugin(), PluginState::InUse);
        [, $neither] = $this->person([Permission::SystemPluginView]);
        [, $imports] = $this->person([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $neither)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $imports)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/plugins?state=inUse&limit=200', headers: $imports)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_a_cursor_the_list_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $this->callOperation('GET', '/api/v1/plugins?cursor=made-up', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/plugins?colour=blue', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('GET', '/api/v1/plugins?state=removed', headers: $as)->assertStatus(400);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person([Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $this->callOperation('GET', '/api/v1/plugins')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/plugins', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
