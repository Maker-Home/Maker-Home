<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Database\Fixtures\PersonFixture;
use Tests\ApiTestCase;

/**
 * The operations of the hardware (docs/design.md D38, HW-3, HW-4, SEC-10, SEC-59, PRM-14): an admin adds a
 * reader and is answered the piece, not set up; set up with a key tied to it, given the reader's preset,
 * it holds the reader's permission, and a reader's key given more holds what it was given; its key is
 * changed, replaced and revoked by the key operations, keeping its hardware and networks; the set-up
 * code's operations are gone; revoking its key and retiring it stop the key; the list is by name with its
 * filters; the key's summary and who added it are given only to a caller who may see them; and the state
 * read of the key answers its hardware, online.
 */
final class HardwareOperationsTest extends HardwareTestCase
{
    public function test_an_admin_adds_a_reader_and_is_answered_the_piece_not_set_up(): void
    {
        $admin = $this->manager();

        $response = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 1', 'type' => 'reader'], $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('name', 'Laser 1')->assertJsonPath('type', 'reader')
            ->assertJsonPath('state', 'notSetUp')->assertJsonPath('location', null)->assertJsonPath('key', null)
            ->assertJsonPath('addedBy.id', $admin['personId'])->assertJsonPath('lastSeenAt', null)->assertJsonPath('software', null);
        $id = (string) $response->json('id');
        $this->assertSame(ApiTestCase::withoutTags((array) $this->callOperation('GET', '/api/v1/hardware/'.$id, headers: $admin['headers'])->assertStatus(200)->json()), ApiTestCase::withoutTags((array) $response->json()), 'It answers the piece as its read gives it.');
        $this->assertArrayNotHasKey('setUpExpiresAt', (array) $response->json());
        $this->assertSame(1, $this->hardwareEntries($id, 'created'));
    }

    public function test_the_reader_set_up_with_its_preset_holds_the_readers_permission_and_its_key_names_it(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $added = $this->addReader($admin['headers'], 'Front door');

        $made = $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201);

        $key = (string) $made->json('key');
        $keys = $this->app->make(IntegrationKeyService::class);
        $record = $keys->liveKeyOf($key);
        $this->assertInstanceOf(IntegrationKey::class, $record);
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd], $keys->heldBy($record->publicId()), 'It holds the reader\'s preset.');
        $this->assertSame([$admin['personId'], 120, ['buildingNetwork' => true, 'ranges' => []]], [$record->made_by_person, $record->heartbeat_interval_seconds, $record->allowedNetworks()?->toStored()]);
        $this->callOperation('GET', '/api/v1/hardware', headers: $this->withKey($key))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $current = $this->current($key)->assertStatus(200);
        $this->assertSame(['access.access.check', 'access.toolSession.end'], $current->json('permissionsHeld'));
        $current->assertJsonPath('hardware.id', $added['id'])->assertJsonPath('hardware.state', 'online')->assertJsonPath('hardware.name', 'Front door')
            ->assertJsonPath('hardware.addedBy', null)->assertJsonPath('hardware.key', null)->assertJsonPath('hardware.screen.layout', '')->assertJsonPath('heartbeatIntervalSeconds', 120);
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertStringNotContainsString($key, (string) $read->getContent(), 'No read shows the key again.');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$record->public_id, headers: $admin['headers'])->assertStatus(200)
            ->assertJsonPath('type', 'general')->assertJsonPath('hardware', ['id' => $added['id'], 'name' => 'Front door', 'type' => 'reader']);
    }

    public function test_a_readers_key_holds_what_it_was_given_and_is_changed_replaced_and_revoked_like_any_key(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $other = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $added = $this->addReader($admin['headers']);
        $made = $this->setUpWithKey($admin['headers'], $added['id'], HardwareType::Reader, ['permissions' => ['access.access.check', 'access.toolSession.end', 'system.job.view', 'system.scheduledJob.view']])->assertStatus(201);
        $keyId = (string) $made->json('integrationKey.id');
        $path = '/api/v1/integrationKeys/'.$keyId;
        $keys = $this->app->make(IntegrationKeyService::class);

        $record = $keys->find($keyId);
        $this->assertInstanceOf(IntegrationKey::class, $record);
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd, Permission::SystemJobView, Permission::SystemScheduledJobView], $keys->heldBy($record->publicId()), 'A reader\'s key given more than its preset holds what it was given.');
        $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed', 'heartbeatIntervalSeconds' => 90], $admin['headers'])->assertStatus(200)->assertJsonPath('name', 'Renamed')->assertJsonPath('heartbeatIntervalSeconds', 90);
        $replaced = $this->callOperation('POST', $path.'/replace', headers: $other['headers'])->assertStatus(201);
        $replaced->assertJsonPath('integrationKey.hardware.id', $added['id'])->assertJsonPath('integrationKey.allowedNetworks', ['buildingNetwork' => true, 'ranges' => []])
            ->assertJsonPath('integrationKey.madeBy.id', $other['personId']);
        $this->current((string) $made->json('key'))->assertStatus(401);
        $this->current((string) $replaced->json('key'))->assertStatus(200)->assertJsonPath('hardware.id', $added['id'])->assertJsonPath('heartbeatIntervalSeconds', 90);
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked')->assertJsonPath('hardware.id', $added['id']);
        $this->current((string) $replaced->json('key'))->assertStatus(401);
        $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked');
    }

    public function test_the_removed_set_up_operations_are_not_found(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $reader = $this->reader($admin['headers']);

        $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => 'mhs_'.str_repeat('Z', 12)])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/hardware/'.$reader['id'].'/setUps', headers: $admin['headers'])->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/hardware/'.$reader['id'].'/key', headers: $admin['headers'])->assertStatus(404);

        $this->current($reader['key'])->assertStatus(200);
    }

    public function test_a_key_reading_its_own_hardware_is_answered_online_and_a_revoked_or_retired_ones_key_is_refused(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $reader = $this->reader($admin['headers']);
        $retired = $this->reader($admin['headers']);

        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.state', 'online');
        $this->assertArrayNotHasKey('setUpExpiresAt', (array) $this->current($reader['key'])->json('hardware'));
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyIdOf($reader['id']), headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);

        foreach ([$reader['key'], $retired['key']] as $key) {
            $this->current($key)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked');
        $this->callOperation('GET', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertJsonPath('state', 'retired');
    }

    public function test_adding_asks_a_recent_reauthentication_and_a_key_without_the_permission_may_not(): void
    {
        $admin = $this->manager();
        $general = $this->makeKey($this->admin()['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->reauthentications->given = false;

        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 2', 'type' => 'reader'], $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertContains([Reauthentication::Recent, 'addHardware', []], $this->reauthentications->asked, 'A standing reauthentication is asked, not one for this call alone.');
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 2', 'type' => 'reader'], $this->withKey($general['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = true;
        $this->addReader($admin['headers']);
    }

    public function test_a_repeat_with_the_same_idempotency_key_adds_once(): void
    {
        $admin = $this->manager();
        $headers = [...$admin['headers'], 'Idempotency-Key' => 'hardware-'.$this->ids->next()->value];
        $name = 'Reader '.$this->ids->next()->value;

        $first = $this->callOperation('POST', '/api/v1/hardware', ['name' => $name, 'type' => 'reader'], $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/hardware', ['name' => $name, 'type' => 'reader'], $headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, $this->stored(Hardware::class)->where('name', $name)->count());
    }

    public function test_a_viewer_reads_and_lists_by_name_and_may_change_nothing(): void
    {
        $admin = $this->manager();
        $viewer = $this->admin([Permission::AccessHardwareView, Permission::MembersPersonView]);
        $tag = $this->ids->next()->value;
        $b = $this->addReader($admin['headers'], 'B '.$tag);
        $a = $this->reader($admin['headers'], 'A '.$tag);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$a['id'], headers: $viewer['headers'])->assertStatus(200);
        $listed = $this->callOperation('GET', '/api/v1/hardware?limit=200', headers: $viewer['headers'])->assertStatus(200);

        $this->assertNull($read->json('key'), 'A caller who may not see keys is not given its key.');
        $this->assertSame($admin['personId'], $read->json('addedBy.id'));
        $names = array_column((array) $listed->json('items'), 'name');
        $this->assertLessThan(array_search('B '.$tag, $names, true), array_search('A '.$tag, $names, true), 'By name.');
        $row = array_values(array_filter((array) $listed->json('items'), static fn (array $item): bool => $item['id'] === $a['id']))[0];
        $this->assertSame($read->json(), $row, 'A row is the read.');
        foreach ([['PATCH', '', ['name' => 'X'], 'access.hardware.edit'], ['DELETE', '', null, 'access.hardware.delete']] as [$method, $tail, $body, $permission]) {
            $this->callOperationFromRead($method, '/api/v1/hardware/'.$b['id'].$tail, $body, $viewer['headers'])->assertStatus(403)->assertJsonPath('error.permission', $permission);
        }
        $this->callOperation('GET', '/api/v1/hardware', headers: $this->callers->signedIn()['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.view');
        $this->callOperation('GET', '/api/v1/hardware')->assertStatus(401);
    }

    public function test_the_key_is_shown_to_a_caller_who_may_see_keys(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access]), Permission::SystemIntegrationKeyView]);
        $reader = $this->reader($admin['headers']);
        $record = $this->app->make(IntegrationKeyService::class)->liveKeyOf($reader['key']);
        $this->assertInstanceOf(IntegrationKey::class, $record);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);

        $this->assertSame(['id' => $record->public_id, 'publicId' => $record->short_code, 'name' => $record->name, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]], ApiTestCase::withoutTags($read->json('key')));
    }

    public function test_the_filters_keep_the_type_and_the_states_and_quiet_is_no_filter(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $notSetUp = $this->addReader($admin['headers']);
        $offline = $this->reader($admin['headers']);
        $this->travel(131)->seconds();
        $online = $this->reader($admin['headers']);
        $revoked = $this->reader($admin['headers']);
        $retired = $this->reader($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyIdOf($revoked['id']), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'retired');
        $ids = fn (string $query): array => array_column((array) $this->callOperation('GET', '/api/v1/hardware?limit=200&'.$query, headers: $admin['headers'])->assertStatus(200)->json('items'), 'id');
        $mine = [$notSetUp['id'], $online['id'], $offline['id'], $revoked['id'], $retired['id']];

        foreach (['notSetUp' => $notSetUp['id'], 'online' => $online['id'], 'offline' => $offline['id'], 'revoked' => $revoked['id']] as $state => $id) {
            $this->assertSame([$id], array_values(array_intersect($ids('state='.$state), $mine)), $state);
        }
        $this->assertSame([$retired['id']], array_values(array_intersect($ids('retired=true'), $mine)), 'A retired piece is asked by the filter of the retired.');
        $this->assertNotContains($retired['id'], $ids(''), 'And left out where it is not.');
        $this->callOperation('GET', '/api/v1/hardware?state=retired', headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $both = array_values(array_intersect($ids('state=online,offline'), $mine));
        sort($both);
        $expected = [$online['id'], $offline['id']];
        sort($expected);
        $this->assertSame($expected, $both, 'Several states are taken with a comma between.');
        $this->assertContains($online['id'], $ids('type=reader'));
        $this->callOperation('GET', '/api/v1/hardware?state=gone', headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/hardware?state=online,', headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/hardware?quiet=true', headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_revoking_its_key_stops_it_at_once_and_setting_up_again_brings_it_back(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $reader = $this->reader($admin['headers']);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyIdOf($reader['id']), headers: $admin['headers'])->assertStatus(200);

        $this->current($reader['key'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked')->assertJsonPath('key', null);
        $new = (string) $this->setUpWithKey($admin['headers'], $reader['id'])->assertStatus(201)->json('key');
        $this->current($new)->assertStatus(200)->assertJsonPath('hardware.state', 'online');
    }

    public function test_retiring_revokes_the_key_and_leaves_the_piece_to_be_read_only(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $reader = $this->reader($admin['headers']);

        $retired = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $again = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);

        $retired->assertJsonPath('state', 'retired');
        $this->assertSame($retired->json(), $again->json());
        $this->current($reader['key'])->assertStatus(401);
        $this->callOperationFromRead('PATCH', '/api/v1/hardware/'.$reader['id'], ['name' => 'Gone'], $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->setUpWithKey($admin['headers'], $reader['id'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$reader['id'].'/screen', ['layout' => '', 'values' => []], $admin['headers'])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'retired');
    }

    public function test_changing_the_name_is_one_entry_and_a_blank_or_undeclared_field_is_refused(): void
    {
        $admin = $this->manager();
        $reader = $this->addReader($admin['headers']);
        $path = '/api/v1/hardware/'.$reader['id'];

        $this->callOperationFromRead('PATCH', $path, ['name' => 'Laser 3'], $admin['headers'])->assertStatus(200)->assertJsonPath('name', 'Laser 3');
        $this->callOperationFromRead('PATCH', $path, ['name' => 'Laser 3'], $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['name' => ''], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PATCH', $path, ['name' => '   '], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', $path, ['type' => 'reader'], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', $path, [], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 4', 'type' => 'lamp'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 4', 'type' => 'reader', 'place' => 'x'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 4', 'type' => 'reader', 'areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd'], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(1, $this->hardwareEntries($reader['id'], 'updated'), 'The name, once.');
    }

    public function test_an_id_that_names_no_hardware_and_another_persons_id_are_not_found_alike(): void
    {
        $admin = $this->manager();
        $person = $this->app->make(PersonFixture::class)->person();

        foreach ([['GET', '', null], ['PATCH', '', ['name' => 'X']], ['DELETE', '', null], ['PUT', '/screen', ['layout' => '', 'values' => []]]] as [$method, $tail, $body]) {
            $nobody = $this->callOperationFromRead($method, '/api/v1/hardware/'.$this->ids->next()->value.$tail, $body, $admin['headers'])->assertStatus(404);
            $someone = $this->callOperationFromRead($method, '/api/v1/hardware/'.$person->public_id.$tail, $body, $admin['headers'])->assertStatus(404);
            $this->assertSame($nobody->json('error'), $someone->json('error'), $method.$tail);
        }
    }

    /**
     * The id of the key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece.
     */
    private function keyIdOf(string $hardwareId): string
    {
        $piece = $this->stored(Hardware::class)->where('public_id', $hardwareId)->firstOrFail();

        return (string) $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->value('public_id');
    }
}
