<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\ProviderState;

/**
 * The operation readProvider (docs/design.md INT-2, INT-4, INT-6, SEC-10): one provider, its settings
 * and whether each is set, never a secret; a provider the caller cannot reach is answered as one that
 * does not exist.
 */
final class ReadProviderTest extends IntegrationsTestCase
{
    public function test_a_provider_is_read_with_its_settings_and_no_secret(): void
    {
        $name = $this->placeProvider();
        $provider = $this->enable($name, ProviderState::HistoryOnly, ['signingSecret' => 'read-secret-value', 'retries' => 3]);
        [$adminId, $as] = $this->person([Permission::SystemProviderView]);
        $this->permissions->reach($adminId, $provider->id);

        $response = $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value, headers: $as);

        // A setting with no value still says its type, so a screen can give a number or a yes or no its first value.
        $response->assertStatus(200)->assertJsonPath('name', $name)->assertJsonPath('state', 'historyOnly')
            ->assertJsonPath('settings.0.isSet', true)->assertJsonPath('settings.0.value', null)->assertJsonPath('settings.3.value', 3)
            ->assertJsonPath('settings.3.type', 'integer')->assertJsonPath('settings.3.description', 'How often it tries.')
            ->assertJsonPath('settings.2.type', 'address');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('read-secret-value', (string) $response->getContent());
    }

    public function test_a_provider_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $provider = $this->provider($this->placeProvider());
        [, $as] = $this->person([Permission::SystemProviderView]);

        $notTheirs = $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/providers/'.$this->ids->next()->value, headers: $as);

        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderView]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('GET', '/api/v1/providers/'.$provider->id->value.'?full=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['full']]]);
    }
}
