<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Http\Requests\IntegrationKeys\SetIntegrationKeyAllowedNetworksRequest;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Carbon\CarbonImmutable;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Hardware\BuildingNetwork;

/**
 * The building's network for a device's key (docs/design.md SEC-60, HW-3, HW-4): a key made with its
 * hardware type's preset names the building's network, and then works only on a connection straight from
 * it. With an empty list both the read of its own state and the access check answer `addressNotAllowed`;
 * an address inside passes; one outside is refused, and so is an inside address the front states on the
 * connector's listener, and an inside connection there with no address stated; a general key, a
 * frontend's key and a person's token that name no network pass with the list empty, and a device's key
 * made then is refused; each refusal is one counted event, and the piece refused still reads online; a
 * key tied to hardware reads what it has stored and nothing else, so one with none stored is used from
 * anywhere, and the keys' operations set and clear its networks as any key's; a working key that names
 * the building's network keeps the list from being emptied, and one with none stored or a revoked one
 * does not; a list that holds what is not an address or a range is refused.
 */
final class BuildingNetworkTest extends HardwareTestCase
{
    /** The front's address header this test names. */
    private const string FRONT_HEADER = 'X-Test-Front';

    public function test_with_an_empty_list_the_state_read_and_the_access_check_are_refused_and_the_key_is_kept(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        BuildingNetwork::set([]);

        $read = $this->current($reader['key']);
        $check = $this->callOperation('POST', '/api/v1/access/check', ['credential' => 'code_'.str_repeat('A', 43), 'action' => 'start'], $this->withKey($reader['key']));

        foreach ([$read, $check] as $refused) {
            $refused->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed')->assertJsonPath('error.message', 'This key may not be used from this network.');
        }
        $this->assertInstanceOf(IntegrationKey::class, $this->app->make(IntegrationKeyService::class)->liveKeyOf($reader['key']), 'The key is kept.');
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'online')->assertJsonPath('key', null);
        $this->assertNotNull($this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('lastSeenAt'), 'A refused piece is still stamped.');
    }

    public function test_an_address_inside_passes_and_one_outside_is_refused_and_counted_once(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        BuildingNetwork::set(['192.0.2.1/24']);
        $keyId = (string) DB::table('integration_keys')->where('hardware_id', DB::table('hardware')->where('public_id', $reader['id'])->value('id'))->value('public_id');

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.state', 'online');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->current($reader['key'])->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        $this->assertSame(1, $this->counted($keyId.' 192.0.2.1'), 'One refusal is one counted event.');
        $this->assertSame(0, $this->counted($keyId.' 192.0.2.1'));
    }

    public function test_an_inside_address_on_the_connectors_listener_is_refused_stated_by_the_front_or_not(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        BuildingNetwork::set(['192.0.2.1/24', '127.0.0.0/8']);
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RateLimitSettings::FRONT_ADDRESS_HEADER, self::FRONT_HEADER));
        $this->app->make(StoredSettings::class)->refresh();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'MH_LISTENER' => TrustedCallerAddress::CONNECTOR_LISTENER]);
        $stated = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($reader['key']), self::FRONT_HEADER => '192.0.2.1', 'X-Forwarded-Proto' => 'https']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1', 'MH_LISTENER' => TrustedCallerAddress::CONNECTOR_LISTENER]);
        $bare = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($reader['key']), 'X-Forwarded-Proto' => 'https']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1', 'MH_LISTENER' => 'direct']);
        $direct = $this->current($reader['key']);
        // The run's database keeps settings, and other tests read the front's header as unset.
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RateLimitSettings::FRONT_ADDRESS_HEADER, RateLimitSettings::DEFAULT_FRONT_ADDRESS_HEADER));

        $stated->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $bare->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $direct->assertStatus(200);
    }

    public function test_a_general_key_a_frontends_key_and_a_persons_token_pass_with_the_list_empty_and_a_devices_key_made_then_is_refused(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage], apart: [Permission::SystemCallerAddressState]);
        $general = $this->makeKey($admin['headers'], ['access.access.check', 'access.toolSession.end']);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);
        $added = $this->addReader($admin['headers']);
        BuildingNetwork::set([]);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        $this->current($general['key'])->assertStatus(200)->assertJsonPath('hardware', null);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->callers->signedIn()['headers'], ...$this->withKey($frontend['key'])])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('POST', '/api/v1/access/check', ['credential' => 'code_'.str_repeat('A', 43), 'action' => 'start'], $this->withKey($general['key']))->assertStatus(200);

        $key = (string) $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201)->json('key');
        $this->current($key)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
    }

    public function test_a_devices_key_made_with_its_preset_names_the_building_network_and_one_with_none_stored_is_used_from_anywhere(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $added = $this->addReader($admin['headers']);
        $made = $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201)->assertJsonPath('integrationKey.allowedNetworks', ['buildingNetwork' => true, 'ranges' => []]);
        $keyId = (string) $made->json('integrationKey.id');
        $key = (string) $made->json('key');
        BuildingNetwork::set(['192.0.2.1/24']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->current($key)->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->current($key)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $this->assertSame(1, $this->counted($keyId.' 192.0.2.1'));

        // A key tied to hardware with nothing stored names no network, and is used from anywhere.
        DB::transaction(function () use ($keyId): void {
            $onRecord = $this->stored(IntegrationKey::class)->where('public_id', $keyId)->firstOrFail();
            $onRecord->allowed_networks = null;
            $onRecord->save();
        });
        $this->current($key)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$keyId, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('allowedNetworks', null);
    }

    public function test_a_devices_networks_are_set_and_cleared_by_the_keys_operations(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $reader = $this->reader($admin['headers']);
        $keyId = (string) DB::table('integration_keys')->where('hardware_id', DB::table('hardware')->where('public_id', $reader['id'])->value('id'))->value('public_id');
        $path = '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks';

        $this->callOperationFromRead('PUT', $path, ['buildingNetwork' => true, 'ranges' => ['203.0.113.0/24']], $admin['headers'])->assertStatus(200)->assertJsonPath('allowedNetworks', ['buildingNetwork' => true, 'ranges' => ['203.0.113.0/24']]);
        $this->app->forgetInstance(SetIntegrationKeyAllowedNetworksRequest::class);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->current($reader['key'])->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('allowedNetworks', null);

        $this->assertNull(DB::table('integration_keys')->where('public_id', $keyId)->value('allowed_networks'));
    }

    public function test_a_working_key_naming_the_building_network_keeps_the_list_from_being_emptied_and_one_with_none_stored_or_revoked_does_not(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $reader = $this->reader($admin['headers']);
        $keyId = (string) DB::table('integration_keys')->where('hardware_id', DB::table('hardware')->where('public_id', $reader['id'])->value('id'))->value('public_id');
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(IntegrationKeySettings::BUILDING_NETWORK_RANGES);
        $this->assertNotNull($declaration);
        $empty = fn (): SettingView|Refusal => $this->asSystem(static fn (): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->set($declaration, [])));
        $now = CarbonImmutable::now();

        // The run's database keeps other tests' working keys that name the building's network, so they are
        // revoked inside a transaction this test rolls back, and the reader's key is the one that names it.
        DB::beginTransaction();
        try {
            BuildingNetwork::set(['192.0.2.1/24']);
            foreach ($this->stored(IntegrationKey::class)->whereNull('revoked_at')->where('public_id', '!=', $keyId)->get() as $other) {
                if ($other->allowedNetworks()?->buildingNetwork === true) {
                    $other->revoked_at = $now;
                    $other->save();
                }
            }
            $onRecord = $this->stored(IntegrationKey::class)->where('public_id', $keyId)->firstOrFail();

            $refused = $empty();
            $onRecord->allowed_networks = null;
            $onRecord->save();
            $noneStored = $empty();
            BuildingNetwork::set(['192.0.2.1/24']);
            $onRecord->allowed_networks = ['buildingNetwork' => true, 'ranges' => []];
            $onRecord->revoked_at = $now;
            $onRecord->save();
            $revoked = $empty();
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }

        $this->assertInstanceOf(Refusal::class, $refused, 'A working key that names the building\'s network keeps it.');
        $this->assertSame('malformed', $refused->code->value);
        $this->assertInstanceOf(SettingView::class, $noneStored, 'A key tied to hardware with none stored names nothing.');
        $this->assertInstanceOf(SettingView::class, $revoked, 'A revoked key names nothing.');
    }

    public function test_a_list_holding_what_is_not_an_address_or_a_range_or_too_many_is_refused(): void
    {
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(IntegrationKeySettings::BUILDING_NETWORK_RANGES);
        $this->assertNotNull($declaration);
        $set = fn (array $value): SettingView|Refusal => $this->asSystem(static fn (): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->set($declaration, $value)));

        foreach ([['nonsense'], ['192.0.2.1/33'], [7], ['a' => '192.0.2.1/8'], array_fill(0, 33, '192.0.2.1')] as $value) {
            $refused = $set($value);
            $this->assertInstanceOf(Refusal::class, $refused, json_encode($value, JSON_THROW_ON_ERROR));
            $this->assertSame('malformed', $refused->code->value);
        }
        $this->assertInstanceOf(SettingView::class, $set(array_fill(0, 32, '192.0.2.1')));
        $this->assertInstanceOf(SettingView::class, $set(['192.0.2.1/24', '2001:db8::/32', '192.0.2.1']));
    }

    /**
     * How many refusals of a hardware's key from outside the building one subject has counted.
     *
     * @param  string  $subject  The key's id, a space and the address.
     */
    private function counted(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::KeyAddressNotAllowed->value)->where('subject', $subject)->sum('count');
    }

    /**
     * Do some work as the system.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:buildingNetwork'), $work);
    }
}
