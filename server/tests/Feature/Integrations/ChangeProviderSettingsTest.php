<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\Permission;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The operation changeProviderSettings (docs/design.md INT-6, SEC-4, SEC-25, SEC-65, AUD-9): only the
 * settings the manifest declares, each of its type; a secret is stored encrypted, never answered and
 * recorded as changed without its value; an address that may not be called is refused; the first change
 * makes the provider's record; each change asks for a fresh proof.
 */
final class ChangeProviderSettingsTest extends IntegrationsTestCase
{
    public function test_settings_are_stored_a_secret_encrypted_and_never_answered_or_recorded(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);
        $secret = 'signing-secret-'.$this->ids->next()->value;

        $response = $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => [
            'signingSecret' => $secret, 'fromName' => 'Front desk', 'endpoint' => 'https://api.example.com/send', 'retries' => 2,
        ]], $as);

        $response->assertStatus(200)->assertJsonPath('settings.0', ['key' => 'signingSecret', 'secret' => true, 'isSet' => true, 'value' => null])
            ->assertJsonPath('settings.1.value', 'Front desk')->assertJsonPath('settings.3.value', 2);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $recordId = DB::table('providers')->where('public_id', $provider->id->value)->value('id');
        $this->assertNotNull($recordId, 'The first change makes the provider\'s record, under the id it was listed under.');
        $row = DB::table('provider_settings')->where('provider_id', $recordId)->where('key', 'signingSecret')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertStringStartsWith('{enc:', (string) $row->encrypted_value);
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->count());
        $this->assertSame(0, DB::table('log_entries')->where('context', 'like', '%'.$secret.'%')->orWhere('message', 'like', '%'.$secret.'%')->count());
        $this->assertSame(['changeProviderSettings'], DB::table('audit_entries')->where('record_kind', 'providerRecord')->where('record_public_id', $provider->id->value)->pluck('operation_id')->all());
    }

    public function test_the_secrets_are_a_store_the_reencryption_covers_after_the_settings(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'current-key-secret']);
        $stores = $this->app->make(ReencryptableStores::class)->all();
        $names = array_map(static fn (ReencryptableStore $store): string => $store->name(), $stores);
        $position = array_search('Provider secrets', $names, true);
        $this->assertIsInt($position);
        $secrets = $stores[$position];
        $rowId = (string) DB::table('provider_settings')->where('provider_id', $provider->recordId)->where('key', 'signingSecret')->value('public_id');

        $this->assertSame('Settings', $names[0]);
        $this->assertTrue($secrets->canReencrypt());
        $this->assertNotContains($rowId, array_map(static fn (StoredSecret $secret): string => $secret->id, $secrets->underOldKeys()), 'A secret under the current keys needs nothing.');
        $this->assertFalse($this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $secrets->reencrypt(new StoredSecret($rowId, '')))));
    }

    public function test_a_null_takes_a_value_away(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['fromName' => 'Front desk']);
        [$adminId, $as] = $this->person([Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['fromName' => null]], $as)
            ->assertStatus(200)->assertJsonPath('settings.1', ['key' => 'fromName', 'secret' => false, 'isSet' => false, 'value' => null]);
    }

    public function test_a_key_the_manifest_does_not_declare_or_a_value_of_another_type_is_refused_and_nothing_is_stored(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['colour' => 'blue']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['settings.colour']]]);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['retries' => 'three']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['settings.retries']]]);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['fromName' => ['nested' => 'x']]], $as)
            ->assertStatus(400);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => [], 'also' => 1], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['also']]]);
        $this->assertNull(DB::table('providers')->where('public_id', $provider->id->value)->value('id'));
    }

    public function test_an_address_that_may_not_be_called_is_refused(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);

        foreach (['http://api.example.com/', 'https://127.0.0.1/', 'https://192.0.2.1/', 'https://user:pass@api.example.com/', 'https://printer.local/'] as $address) {
            $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['endpoint' => $address]], $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'addressRefused');
        }
    }

    public function test_each_change_asks_for_a_fresh_proof_and_another_persons_provider_is_not_found(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderChangeKeys]);
        [, $other] = $this->person([Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);
        $this->proofs->given = false;

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['fromName' => 'x']], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
        $this->proofs->given = true;
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['fromName' => 'x']], $other)->assertStatus(404);
        $this->assertSame('each', $this->proofs->asked[0][0]->value);
    }
}
