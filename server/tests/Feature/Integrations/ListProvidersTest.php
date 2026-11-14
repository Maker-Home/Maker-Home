<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\MessageTransport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\ProviderState;

/**
 * The operation listProviders (docs/design.md INT-2, ADM-4): every provider whose folder is in place, as
 * its manifest describes it, in name order, by capability and state, a page at a time; a secret is never
 * in it.
 */
final class ListProvidersTest extends IntegrationsTestCase
{
    public function test_every_installed_provider_is_listed_as_its_manifest_describes_it(): void
    {
        $name = $this->placeProvider();
        $this->enable($name, ProviderState::InUse, ['signingSecret' => 'listed-secret-value', 'fromName' => 'The front desk']);
        [, $as] = $this->person([Permission::SystemProviderView]);

        $response = $this->callOperation('GET', '/api/v1/providers?limit=200', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('listed-secret-value', (string) $response->getContent());
        /** @var list<array<string, mixed>> $listed */
        $listed = (array) $response->json('items');
        $items = collect($listed);
        $this->assertContains('TinyEcho', $items->pluck('name')->all());
        $mine = $items->firstWhere('name', $name);
        $this->assertIsArray($mine);
        $this->assertSame(['messageTransport', MessageTransport::VERSION, 'inUse', ['carriesEmail'], 'A key that can only send.', [], 0],
            [$mine['capability'], $mine['interfaceVersion'], $mine['state'], $mine['abilities'], $mine['leastAuthority'], $mine['listensTo'], $mine['recentFaultCount']]);
        $this->assertSame([
            ['key' => 'signingSecret', 'type' => 'text', 'description' => 'The secret calls are signed with.', 'secret' => true, 'isSet' => true, 'value' => null],
            ['key' => 'fromName', 'type' => 'text', 'description' => 'Who messages come from.', 'secret' => false, 'isSet' => true, 'value' => 'The front desk'],
            ['key' => 'endpoint', 'type' => 'address', 'description' => 'Where it sends.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'retries', 'type' => 'integer', 'description' => 'How often it tries.', 'secret' => false, 'isSet' => false, 'value' => null],
        ], $mine['settings']);
        $this->assertStringEndsWith('/api/v1/providers/'.$mine['id'].'/incomingWebhooks', (string) $mine['incomingWebhookAddress']);
        $tiny = $items->firstWhere('name', 'TinyEcho');
        $this->assertIsArray($tiny);
        $this->assertArrayHasKey('incomingWebhookAddress', $tiny);
        $this->assertNull($tiny['incomingWebhookAddress'], 'A provider that receives no calls has no address.');
    }

    public function test_the_list_is_filtered_by_state_and_capability_and_paged_in_name_order(): void
    {
        $first = $this->placeProvider();
        $second = $this->placeProvider();
        $this->enable($first, ProviderState::Closing);
        $this->enable($second, ProviderState::Closing);
        [, $as] = $this->person([Permission::SystemProviderView]);

        $closing = array_column((array) $this->callOperation('GET', '/api/v1/providers?state=closing&limit=200', headers: $as)->assertStatus(200)->json('items'), 'name');
        $challenges = $this->callOperation('GET', '/api/v1/providers?capability=challengeProvider', headers: $as)->assertStatus(200)->json('items');
        $page = $this->callOperation('GET', '/api/v1/providers?limit=1', headers: $as)->assertStatus(200);
        $next = $this->callOperation('GET', '/api/v1/providers?limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertContains($first, $closing);
        $this->assertContains($second, $closing);
        $this->assertNotContains('TinyEcho', $closing);
        $this->assertSame([], $challenges);
        $this->assertCount(1, (array) $page->json('items'));
        $this->assertGreaterThan(0, strcmp((string) $next->json('items.0.name'), (string) $page->json('items.0.name')));
    }

    public function test_a_cursor_the_list_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemProviderView]);

        $this->callOperation('GET', '/api/v1/providers?cursor=made-up', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/providers?colour=blue', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('GET', '/api/v1/providers?state=removed', headers: $as)->assertStatus(400);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [, $personal] = $this->person([Permission::SystemProviderView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/providers')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/providers', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/providers', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
