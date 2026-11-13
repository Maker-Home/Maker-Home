<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;

/**
 * The operation listProviderFaults (docs/design.md INT-11, ADM-4): each time a provider threw, timed out
 * or answered nonsense, the newest first, with the request it happened in; another person's provider is
 * answered as one that does not exist.
 */
final class ListProviderFaultsTest extends IntegrationsTestCase
{
    public function test_a_providers_faults_are_listed_the_newest_first_and_counted_on_the_provider(): void
    {
        $name = $this->placeProvider();
        $provider = $this->provider($name);
        [$adminId, $as] = $this->person([Permission::SystemProviderView, Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);
        $this->script->misbehave($name, 'selfTest', 'throw');
        $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: $as)->assertStatus(200);
        $this->script->misbehave($name, 'selfTest', 'nonsenseValue');
        $test = $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: $as)->assertStatus(200);

        $response = $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value.'/faults', headers: $as);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null)->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.kind', 'nonsense')->assertJsonPath('items.1.kind', 'threw')
            ->assertJsonPath('items.0.summary', 'messageTransport.selfTest: A value it answered breaks its contract.')
            ->assertJsonPath('items.0.requestId', $test->headers->get('MH-Request-Id'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value, headers: $as)->assertJsonPath('recentFaultCount', 2);
    }

    public function test_another_persons_provider_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderView]);
        [, $other] = $this->person([Permission::SystemProviderView]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value.'/faults', headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value.'/faults?kind=threw', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['kind']]]);
    }
}
