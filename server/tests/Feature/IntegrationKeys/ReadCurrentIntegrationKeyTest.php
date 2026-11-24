<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The operation readCurrentIntegrationKey (docs/design.md API-22, INT-14, D38): a key reads its own state,
 * whatever it is for, and the answer is exactly what the reader's contract writes out, with the hardware
 * the key stands for whole, or null for a key that stands for none; what it holds follows its maker's roles; a call with no key, a revoked
 * key or a person's token alone is refused as no credential; a frontend's key beside a person's token
 * reads the key's state; `current` is never read as a key's id; the answer names nobody and nothing of
 * another key, takes no input and is never stored.
 */
final class ReadCurrentIntegrationKeyTest extends IntegrationKeysTestCase
{
    /** Where the key reads its own state. */
    private const string PATH = '/api/v1/integrationKeys/current';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        BuildingNetwork::allowLoopback($this->address);
    }

    public function test_a_key_that_stands_for_no_hardware_is_answered_its_state_and_null_byte_for_byte(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $made = $this->makeKey($admin['headers'], ['access.access.check', 'access.toolSession.end'], ['name' => 'Sample reader']);

        $read = $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']));

        $read->assertStatus(200);
        $this->assertSame('{"etag":'.json_encode((string) $read->json('etag')).',"name":"Sample reader","permissionsHeld":["access.check.start"],"heartbeatIntervalSeconds":null,"expiresAt":null,"hardware":null}', $read->getContent());
    }

    public function test_a_readers_key_is_answered_its_hardware_whole_with_its_words_byte_for_byte(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Sample reader', 'type' => 'reader'], $admin['headers'])->assertStatus(201);
        $hardwareId = (string) $added->json('id');
        $key = (string) $this->callOperation('POST', '/api/v1/integrationKeys', DeviceKeys::body($hardwareId, HardwareType::Reader, 'Sample reader'), $admin['headers'])->assertStatus(201)->json('key');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$hardwareId.'/screen', ['layout' => 'welcome', 'values' => ['heading' => 'Welcome', 'place' => 'Sample place', 'link' => 'https://example.org', 'note' => 'Scan your code here']], $admin['headers'])->assertStatus(200);

        $read = $this->callOperation('GET', self::PATH, headers: [...$this->withKey($key), 'User-Agent' => 'makerhome-reader/1.4.0']);

        $read->assertStatus(200);
        $this->assertSame('{"etag":'.json_encode((string) $read->json('etag')).',"name":"Sample reader","permissionsHeld":["access.check.start"],"heartbeatIntervalSeconds":30,"expiresAt":null,"hardware":{"id":"'.$hardwareId.'","etag":'.json_encode((string) $read->json('hardware.etag')).',"name":"Sample reader","createdAt":"'.$added->json('createdAt').'","type":"reader","credentialTypes":["badge","classPass"],"location":null,"area":null,"inService":true,"outOfServiceReason":null,"state":"online","lastSeenAt":"'.$read->json('hardware.lastSeenAt').'","software":{"name":"makerhome-reader","version":"1.4.0"},"release":null,"releaseNotTaken":null,"faults":[],"faultsReportedAt":null,"screen":{"layout":"welcome","values":{"heading":"Welcome","place":"Sample place","link":"https://example.org","note":"Scan your code here"}},"demonstration":null,"pointedAt":null,"session":null,"unlockedUntil":null,"key":null,"addedBy":null}}', $read->getContent());
        $this->assertNotNull($read->json('hardware.lastSeenAt'), 'The read is a call of the key, and is seen.');
        foreach (['heartbeat', 'saysItIs', 'place'] as $gone) {
            $this->assertArrayNotHasKey($gone, (array) $read->json('hardware'));
        }
    }

    public function test_it_answers_how_often_the_key_is_expected_to_call_and_when_it_ends(): void
    {
        $admin = $this->admin();
        $expiresAt = now()->addDays(3)->utc()->startOfSecond();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 120, 'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s\Z')]);

        $read = $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']))->assertStatus(200);

        $read->assertJsonPath('heartbeatIntervalSeconds', 120);
        $this->assertSame($expiresAt->getTimestamp(), strtotime((string) $read->json('expiresAt')));
    }

    public function test_a_key_whose_maker_lost_a_role_reads_what_it_was_given(): void
    {
        $maker = $this->admin(apart: [Permission::ReportsReportRunExportPersonalData]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Members ? Level::View : Level::None;
        }
        $members = $this->app->make(RoleGrantService::class)->give($maker['person'], $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), [])), null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $members);
        $made = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view', 'members.person.identify', 'members.personList.view'], ['expiresAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']))->assertStatus(200)->assertJsonPath('permissionsHeld', ['system.job.view', 'system.scheduledJob.view', 'members.person.identify', 'members.personList.view']);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($members, ActedBy::system()));

        $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']))->assertStatus(200)->assertJsonPath('permissionsHeld', ['system.job.view', 'system.scheduledJob.view', 'members.person.identify', 'members.personList.view']);
    }

    public function test_no_key_a_revoked_key_and_a_persons_token_alone_are_each_refused_as_no_credential(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        $none = $this->callOperation('GET', self::PATH);
        $token = $this->callOperation('GET', self::PATH, headers: $member['headers']);
        $personalToken = $this->callOperation('GET', self::PATH, headers: $personal['headers']);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $admin['headers']))->assertStatus(200);
        $revoked = $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']));

        foreach ([$none, $token, $personalToken, $revoked] as $refused) {
            $refused->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $this->assertSame($none->json('error.code'), $token->json('error.code'));
    }

    public function test_a_frontends_key_beside_a_persons_token_reads_the_keys_own_state(): void
    {
        $admin = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state'], ['name' => 'Sample frontend']);
        $member = $this->callers->signedIn();

        $read = $this->callOperation('GET', self::PATH, headers: [...$member['headers'], ...$this->withKey($frontend['key'])]);

        $read->assertStatus(200)->assertJsonPath('name', 'Sample frontend')->assertJsonPath('permissionsHeld', ['system.callerAddress.state']);
    }

    public function test_current_is_never_read_as_an_id_and_a_key_is_still_read_by_its_id(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['name' => 'Read by its id']);

        $this->callOperation('GET', self::PATH, headers: $admin['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('id', $made['id'])->assertJsonPath('name', 'Read by its id');
        $this->callOperation('PATCH', self::PATH, ['name' => 'No'], $admin['headers'])->assertStatus(404);
    }

    public function test_the_answer_names_nobody_and_nothing_of_another_key_and_takes_no_input(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['name' => 'Another key']);
        $schemas = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true);
        $this->assertIsArray($schemas);

        $read = $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']))->assertStatus(200);

        $this->assertSame(['etag', 'name', 'permissionsHeld', 'heartbeatIntervalSeconds', 'expiresAt', 'hardware'], array_keys((array) $read->json()));
        $this->assertSame(['etag', 'name', 'permissionsHeld', 'heartbeatIntervalSeconds', 'expiresAt', 'hardware'], array_keys($schemas['components']['schemas']['currentIntegrationKey']['properties']));
        $this->assertSame(['layout', 'values'], array_keys($schemas['components']['schemas']['hardwareScreen']['properties']));
        $content = (string) $read->getContent();
        foreach ([$admin['personId'], $made['id'], 'Another key', $this->address] as $absent) {
            $this->assertStringNotContainsString($absent, $content);
        }
        $this->callOperation('GET', self::PATH.'?inService=true', headers: $this->withKey($made['key']))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inService']]]);
        $this->callOperation('GET', self::PATH, ['name' => 'Mine'], $this->withKey($made['key']))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_read_with_a_key_is_heard_from_as_any_call_with_a_key_is(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 600]);
        $this->assertNull(DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')->where('integration_keys.public_id', $made['id'])->value('last_used_at'));

        $this->callOperation('GET', self::PATH, headers: $this->withKey($made['key']))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('quiet', false);
        $this->assertNotNull(DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')->where('integration_keys.public_id', $made['id'])->value('last_used_at'));
    }
}
