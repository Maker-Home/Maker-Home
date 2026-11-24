<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Http\Requests\IntegrationKeys\SetIntegrationKeyAllowedNetworksRequest;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Hardware\BuildingNetwork;

/**
 * Where an integration key may be used from (docs/design.md API-22, SEC-60, SEC-54): a key with ranges of
 * its own is taken inside them and refused outside, for IPv4 and IPv6, a single address and a range, an
 * IPv4 address written as IPv6 matched as itself, each
 * refusal counted against the key and the address; a key with none set is not held; a key that names the
 * building's network follows the setting as it changes, is refused while it is empty, and is refused
 * through the connector's listener, where its own ranges hold the address the front states; an address a
 * caller states is believed only from a frontend's key, which is held to its own connection. Setting and
 * clearing answer the key with its new tag, ask the permission and a recent reauthentication, refuse what
 * is malformed by its index, a revoked key and another person's id, and are open to a key; replacing keeps
 * the networks. The building's list is not emptied while a working key names it.
 *
 * Each test puts back the building's network, and the front's header where it set it.
 */
final class KeyNetworksTest extends IntegrationKeysTestCase
{
    /** The front's address header this test names. */
    private const string FRONT_HEADER = 'X-Test-Front';

    /** @var list<mixed> The building's network as the test found it. */
    private array $building = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $stored = $this->app->make(StoredSettings::class);
        $stored->refresh();
        $this->building = array_values($stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
    }

    #[\Override]
    protected function tearDown(): void
    {
        /** @var list<string> $building */
        $building = $this->building;
        BuildingNetwork::set($building);
        parent::tearDown();
    }

    /**
     * Call as an admin, forgetting the form request of setting the networks as the base forgets its own.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(SetIntegrationKeyAllowedNetworksRequest::class);

        return $response;
    }

    public function test_a_key_with_ranges_is_taken_inside_them_and_refused_outside_for_ipv4_and_ipv6_counted_against_the_key_and_address(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.7', '2001:db8:77::/48', '198.51.100.77/24']]]);

        $this->assertSame(['buildingNetwork' => false, 'ranges' => ['203.0.113.7', '2001:db8:77::/48', '198.51.100.0/24']], self::withoutTags($this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->json('allowedNetworks')));
        foreach (['203.0.113.7' => 200, '203.0.113.8' => 403, '2001:db8:77:5::9' => 200, '2001:db8:78::1' => 403, '198.51.100.200' => 200, '198.51.101.1' => 403] as $address => $status) {
            $answer = $this->fromAddress($address, $made['key'])->assertStatus($status);
            if ($status === 403) {
                $answer->assertJsonPath('error.code', 'addressNotAllowed')->assertJsonPath('error.message', 'This key may not be used from this network.');
                $this->assertSame(1, $this->counted($made['id'].' '.$address), $address);
            }
        }
        $this->assertSame(0, $this->counted($made['id'].' 203.0.113.7'));
    }

    public function test_an_ipv4_address_written_as_ipv6_is_matched_as_the_ipv4_address_it_is(): void
    {
        $admin = $this->admin();
        $inside = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['192.0.2.1/8']]]);
        $outside = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['192.0.2.1/16']]]);

        $this->fromAddress('::ffff:192.0.2.1', $inside['key'])->assertStatus(200);
        $this->fromAddress('::ffff:192.0.2.1', $outside['key'])->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
    }

    public function test_a_key_with_none_set_is_not_held_and_nor_is_one_cleared(): void
    {
        $admin = $this->admin();
        $open = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $cleared = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.0/24']]]);
        $this->fromAddress('198.51.100.9', $cleared['key'])->assertStatus(403);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$cleared['id'].'/allowedNetworks', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('allowedNetworks', null);

        $this->fromAddress('198.51.100.9', $open['key'])->assertStatus(200);
        $this->fromAddress('198.51.100.9', $cleared['key'])->assertStatus(200);
        $this->assertNull(DB::table('integration_keys')->where('public_id', $open['id'])->value('allowed_networks'));
    }

    public function test_a_key_naming_the_building_network_follows_the_setting_and_is_refused_through_the_connector_and_while_it_is_empty(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]]);
        BuildingNetwork::set(['192.0.2.0/24']);

        $this->fromAddress('192.0.2.10', $made['key'])->assertStatus(200);
        $this->fromAddress('198.51.100.3', $made['key'])->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'MH_LISTENER' => TrustedCallerAddress::CONNECTOR_LISTENER]);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'X-Forwarded-Proto' => 'https'])->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        BuildingNetwork::set(['198.51.100.0/24']);
        $this->fromAddress('192.0.2.10', $made['key'])->assertStatus(403);
        $this->fromAddress('198.51.100.3', $made['key'])->assertStatus(200);
        BuildingNetwork::set([]);
        $this->fromAddress('198.51.100.3', $made['key'])->assertStatus(403);
    }

    public function test_through_the_connector_a_keys_own_ranges_hold_the_address_the_front_states(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.0/24']]]);
        $this->app->make(SettingFixture::class)->set(RateLimitSettings::FRONT_ADDRESS_HEADER, self::FRONT_HEADER);
        $this->app->make(StoredSettings::class)->refresh();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'MH_LISTENER' => TrustedCallerAddress::CONNECTOR_LISTENER]);
        $inside = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), self::FRONT_HEADER => '203.0.113.9', 'X-Forwarded-Proto' => 'https']);
        $outside = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), self::FRONT_HEADER => '198.51.100.9', 'X-Forwarded-Proto' => 'https']);
        // The run's database keeps settings, and other tests read the front's header as unset.
        $this->app->make(SettingFixture::class)->set(RateLimitSettings::FRONT_ADDRESS_HEADER, RateLimitSettings::DEFAULT_FRONT_ADDRESS_HEADER);
        $this->app->make(StoredSettings::class)->refresh();

        $inside->assertStatus(200);
        $outside->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $this->assertSame(1, $this->counted($made['id'].' 198.51.100.9'));
    }

    public function test_a_stated_address_is_believed_only_from_a_frontends_key_which_is_held_to_its_own_connection(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage], apart: [Permission::SystemCallerAddressState]);
        $general = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.0/24']]]);
        $ownConnection = $this->makeKey($admin['headers'], ['system.callerAddress.state'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => [$this->address]]]);
        $statedOnly = $this->makeKey($admin['headers'], ['system.callerAddress.state'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['198.51.100.0/24']]]);
        $stating = static fn (array $key, string $address): array => ['MH-Integration-Key' => $key['key'], 'MH-Caller-Address' => $address];

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $stating($general, '203.0.113.5'))->assertStatus(403);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $stating($ownConnection, '198.51.100.5'))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $stating($statedOnly, '198.51.100.5'))->assertStatus(403);

        $this->assertSame(1, $this->counted($general['id'].' '.$this->address), 'Held to the connection, as the address it states is not believed.');
        $this->assertSame(1, $this->counted($statedOnly['id'].' '.$this->address));
    }

    public function test_setting_and_clearing_answer_the_key_with_a_new_tag_and_replacing_keeps_the_networks(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'];
        $before = $this->callOperation('GET', $path, headers: $admin['headers'])->json('etag');

        $set = $this->callOperationFromRead('PUT', $path.'/allowedNetworks', ['buildingNetwork' => true, 'ranges' => ['192.0.2.1/16']], $admin['headers'])->assertStatus(200);
        $replaced = $this->callOperation('POST', $path.'/replace', headers: $admin['headers'])->assertStatus(201);
        $cleared = $this->callOperationFromRead('DELETE', $path.'/allowedNetworks', headers: $admin['headers'])->assertStatus(200);

        $this->assertSame(['buildingNetwork' => true, 'ranges' => ['192.0.2.1/16']], self::withoutTags($set->json('allowedNetworks')));
        $this->assertNotSame($before, $set->json('etag'));
        $this->assertSame('no-store', $set->headers->get('Cache-Control'));
        $this->assertSame(['buildingNetwork' => true, 'ranges' => ['192.0.2.1/16']], self::withoutTags($replaced->json('integrationKey.allowedNetworks')));
        $this->assertNull($cleared->json('allowedNetworks'));
        $this->assertNotSame($set->json('etag'), $cleared->json('etag'));
        $this->assertSame(3, $this->entries($made['id'], 'updated'), 'Set, replaced and cleared, each once.');
    }

    public function test_what_is_sent_is_refused_as_malformed_naming_the_entry_and_nothing_is_written(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'].'/allowedNetworks';
        $cases = [
            'ranges.0' => ['buildingNetwork' => false, 'ranges' => ['nonsense']],
            'ranges.1' => ['buildingNetwork' => false, 'ranges' => ['192.0.2.1/8', '0.0.0.0/0']],
            'ranges.2' => ['buildingNetwork' => true, 'ranges' => ['192.0.2.1/8', '192.0.2.1', '192.0.2.1/32']],
            'ranges' => ['buildingNetwork' => false, 'ranges' => []],
            'buildingNetwork' => ['ranges' => ['192.0.2.1']],
        ];
        foreach ($cases as $field => $body) {
            $this->callOperationFromRead('PUT', $path, $body, $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->callOperationFromRead('PUT', $path, ['buildingNetwork' => false, 'ranges' => array_map(static fn (int $n): string => '10.0.0.'.$n, range(1, 33))], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['ranges']]]);
        $this->callOperationFromRead('PUT', $path, ['buildingNetwork' => true, 'ranges' => [], 'scope' => 'all'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => ['system.job.view', 'system.scheduledJob.view'], 'allowedNetworks' => ['buildingNetwork' => false, 'ranges' => []]], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['allowedNetworks.ranges']]]);

        $this->assertNull(DB::table('integration_keys')->where('public_id', $made['id'])->value('allowed_networks'));
        $this->assertSame(0, $this->entries($made['id'], 'updated'));
    }

    public function test_the_operations_ask_the_permission_and_a_reauthentication_refuse_a_revoked_key_and_another_persons_id_and_are_open_to_a_key(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'].'/allowedNetworks';
        $body = ['buildingNetwork' => true, 'ranges' => []];
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        foreach ([['PUT', $body], ['DELETE', null]] as [$method, $sent]) {
            $this->callOperation($method, $path, $sent)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperation($method, $path, $sent, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, $path, $sent, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, '/api/v1/integrationKeys/'.$admin['personId'].'/allowedNetworks', $sent, $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->reauthentications->given = false;
        $this->reauthentications->asked = [];
        $this->callOperationFromRead('PUT', $path, $body, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame([['recent', 'setIntegrationKeyAllowedNetworks'], ['recent', 'clearIntegrationKeyAllowedNetworks']],
            array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->assertNull(DB::table('integration_keys')->where('public_id', $made['id'])->value('allowed_networks'));
        $this->reauthentications->given = true;

        $manager = $this->makeKey($admin['headers'], ['system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.integrationKey.view']);
        $this->callOperationFromRead('PUT', $path, $body, $this->withKey($manager['key']))->assertStatus(200)->assertJsonPath('allowedNetworks.buildingNetwork', true);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('PUT', $path, $body, $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_building_list_is_not_emptied_while_a_working_key_names_it(): void
    {
        $admin = $this->admin();
        $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]]);
        BuildingNetwork::set(['192.0.2.0/24']);
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(IntegrationKeySettings::BUILDING_NETWORK_RANGES);
        $this->assertNotNull($declaration);

        $emptied = DB::transaction(static fn (): SettingView|Refusal => $store->set($declaration, []));

        $this->assertInstanceOf(Refusal::class, $emptied);
        $this->assertSame('malformed', $emptied->code->value);
        $stored = $this->app->make(StoredSettings::class);
        $stored->refresh();
        $this->assertSame(['192.0.2.0/24'], $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
        $this->assertNull(IntegrationKeySettings::buildingNetworkCheck(static fn (): bool => false)([]), 'With no working key naming it, the list may be emptied.');
    }

    /**
     * Read a key's own state from an address.
     *
     * @param  string  $address  The connection's address.
     * @param  string  $key  The key's text.
     * @return TestResponse<Response>
     */
    private function fromAddress(string $address, string $key): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        return $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($key));
    }

    /**
     * How many refusals of a key from outside its networks one subject has counted.
     *
     * @param  string  $subject  The key's id, a space and the address.
     */
    private function counted(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::KeyAddressNotAllowed->value)->where('subject', $subject)->sum('count');
    }
}
