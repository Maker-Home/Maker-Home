<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hardware\SetHardwareSettingsRequest;
use App\Models\Hardware\Hardware;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TableText;

/**
 * A camera barcode reader's settings (docs/design.md HW-17, HW-18), and the two general types of setting it brings:
 * a secret, kept encrypted, never in the audit trail, answered as its text only to the piece's own key on
 * its own read and as true to everyone else, kept where it is left out and cleared by null; and a hardware
 * setting, which names hardware on record, not retired, that holds a lock. The camera barcode reader's rules across
 * its settings, and who may set them.
 */
final class CameraBarcodeReaderSettingsTest extends HardwareTestCase
{
    public function test_a_secret_is_answered_as_its_text_only_to_the_pieces_own_key_on_its_own_read(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $password = 'camera-'.bin2hex(random_bytes(8));
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.20', 'password' => $password])->assertStatus(200)->assertJsonPath('settings.password', true);

        $this->assertSame($password, $this->current($camera['key'])->assertStatus(200)->json('hardware.settings.password'), 'Its own key reads the text.');
        $this->assertTrue($this->callOperation('GET', '/api/v1/hardware/'.$camera['id'], headers: $manager['headers'])->assertStatus(200)->json('settings.password'), 'A person reads that it is set.');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/hardware?limit=200', headers: $manager['headers'])->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $camera['id']));
        $this->assertTrue($listed[0]['settings']['password'] ?? null, 'The list answers that it is set.');

        $other = $this->camera($manager['headers']);
        $this->assertNull($this->current($other['key'])->assertStatus(200)->json('hardware.settings.password'), 'Another piece\'s key reads its own, which is not set.');
        $viewer = $this->admin([Permission::AccessHardwareView, Permission::SystemIntegrationKeyView]);
        $read = (string) $this->callOperation('GET', '/api/v1/hardware/'.$camera['id'], headers: $viewer['headers'])->assertStatus(200)->getContent();
        $this->assertStringNotContainsString($password, $read, 'No reader of the hardware but its own key is given the text.');
    }

    public function test_a_secret_is_kept_encrypted_kept_where_left_out_cleared_by_null_and_never_in_the_audit_trail(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $password = 'camera-'.bin2hex(random_bytes(8));
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.20', 'password' => $password])->assertStatus(200);
        $stored = $this->stored(Hardware::class)->where('public_id', $camera['id'])->sole();
        $this->assertNotNull($stored->encrypted_settings);
        $this->assertTrue(TableText::anyHolds(['hardware'], $camera['id']), 'The search reads the hardware table.');
        $this->assertFalse(TableText::anyHolds(['hardware', 'audit_entries', 'audit_sensitive_values'], $password), 'The text is kept encrypted, and the audit trail never holds it.');

        $entries = $this->hardwareEntries($camera['id'], 'updated');
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.21'])->assertStatus(200)->assertJsonPath('settings.password', true);
        $this->assertSame($password, $this->current($camera['key'])->json('hardware.settings.password'), 'Left out, it keeps its value.');
        $this->assertSame($entries + 1, $this->hardwareEntries($camera['id'], 'updated'));
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.21', 'password' => $password])->assertStatus(200);
        $this->assertSame($entries + 1, $this->hardwareEntries($camera['id'], 'updated'), 'The same secret again writes nothing.');

        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.21', 'password' => "two\nlines"])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.21', 'password' => ''])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.21', 'password' => null])->assertStatus(200)->assertJsonPath('settings.password', null);
        $this->assertNull($this->current($camera['key'])->json('hardware.settings.password'), 'Null clears it.');
        $this->assertNull($this->stored(Hardware::class)->where('public_id', $camera['id'])->sole()->encrypted_settings);
    }

    public function test_a_hardware_setting_names_hardware_on_record_not_retired_that_holds_a_lock(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $door = $this->addReader($manager['headers']);
        $display = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Display '.$this->ids->next()->value, 'type' => 'wallDisplay'], $manager['headers'])->assertStatus(201)->json('id');
        $retired = $this->addReader($manager['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $manager['headers'])->assertStatus(200);

        foreach (['no such hardware' => str_repeat('A', PublicId::LENGTH), 'not an id' => 'door', 'no lock' => $display, 'retired' => $retired['id']] as $why => $id) {
            $answer = $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.20', 'door' => $id])->assertStatus(400);
            $this->assertSame(['settings.door'], array_keys((array) $answer->json('error.fields')), "A door that is {$why} is refused by its name.");
            $this->assertSame('Choose hardware that holds a lock.', ((array) $answer->json('error.fields'))['settings.door'] ?? null, "A door that is {$why} is refused in the one sentence.");
        }
        $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.20', 'door' => $door['id']])->assertStatus(200)->assertJsonPath('settings.door', $door['id']);
        $this->assertSame($door['id'], $this->current($camera['key'])->json('hardware.settings.door'));
    }

    public function test_the_camera_readers_rules_across_its_settings_are_refused_by_the_setting_each_is_about(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $refused = [
            ['address', []],
            ['address', ['address' => 'http://192.0.2.20']],
            ['allowedSays', ['address' => '192.0.2.20', 'allowedSays' => 'quickReply', 'allowedQuickReply' => 3]],
            ['allowedQuickReply', ['address' => '192.0.2.20', 'cameraType' => 'reolinkDoorbell', 'allowedSays' => 'quickReply']],
            ['refusedSpeech', ['address' => '192.0.2.20', 'refusedSays' => 'speech']],
            ['openSeconds', ['address' => '192.0.2.20', 'openSeconds' => 4]],
        ];
        foreach ($refused as [$field, $values]) {
            $answer = $this->setSettings($manager['headers'], $camera['id'], $values)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['settings.'.$field], array_keys((array) $answer->json('error.fields')), "{$field} is refused by its name, and nothing else is.");
        }
        $this->setSettings($manager['headers'], $camera['id'], ['address' => 'doorbell.local:554', 'cameraType' => 'reolinkDoorbell', 'allowedSays' => 'quickReply', 'allowedQuickReply' => 3, 'refusedSays' => 'speech', 'refusedSpeech' => 'Not allowed'])
            ->assertStatus(200)->assertJsonPath('settings.openSeconds', 10)->assertJsonPath('settings.allowedQuickReply', 3);
    }

    public function test_the_settings_are_set_only_with_the_permission_for_the_piece_a_steward_within_their_area(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $outside = $this->camera($manager['headers']);

        $viewer = $this->admin([Permission::AccessHardwareView]);
        $this->setSettings($viewer['headers'], $camera['id'], ['address' => '192.0.2.20'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->current($camera['key'])->json('hardware.settings.address'));

        $steward = $this->steward($camera['areaId']);
        $this->setSettings($steward, $camera['id'], ['address' => '192.0.2.20'])->assertStatus(200)->assertJsonPath('settings.address', '192.0.2.20');
        $this->setSettings($steward, $outside['id'], ['address' => '192.0.2.20'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $doorOutside = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $outside['areaId']]], $manager['headers'])->assertStatus(201)->json('id');
        $answer = $this->setSettings($steward, $camera['id'], ['address' => '192.0.2.20', 'door' => $doorOutside])->assertStatus(400);
        $this->assertSame(['settings.door'], array_keys((array) $answer->json('error.fields')), 'A door outside the steward\'s area is refused as one that names nothing.');

        $this->setSettings($this->withKey($camera['key']), $camera['id'], ['address' => '192.0.2.99'])->assertStatus(403);
        $this->assertSame('192.0.2.20', $this->current($camera['key'])->json('hardware.settings.address'), 'Its own key cannot set its settings.');
    }

    public function test_the_camera_readers_key_unlocks_the_door_at_its_area_for_a_few_seconds(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $door = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $camera['areaId']]], $manager['headers'])->assertStatus(201)->json('id');
        $doorKey = $this->keyFor($door);
        $this->current($doorKey)->assertStatus(200);

        $this->callOperation('POST', '/api/v1/hardware/'.$door.'/unlock', ['seconds' => 5], $this->withKey($camera['key']))->assertStatus(200);
        $this->assertNotNull($this->current($doorKey)->json('hardware.unlockedUntil'), 'The door reads that it is unlocked.');
    }

    public function test_a_camera_reader_holds_no_latch_so_it_is_unlocked_by_no_one_and_named_as_no_door(): void
    {
        $manager = $this->manager();
        $camera = $this->camera($manager['headers']);
        $other = $this->camera($manager['headers']);

        $this->assertSame('noLatch', $this->callOperation('GET', '/api/v1/hardware/'.$other['id'], headers: $manager['headers'])->assertStatus(200)->json('cannotUnlockReason'));
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$other['id'].'/unlock', ['seconds' => 60], $manager['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$other['id'].'/lock', headers: $manager['headers'])->assertStatus(404);
        $answer = $this->setSettings($manager['headers'], $camera['id'], ['address' => '192.0.2.20', 'door' => $other['id']])->assertStatus(400);
        $this->assertSame(['settings.door' => 'Choose hardware that holds a lock.'], self::withoutTags((array) $answer->json('error.fields')), 'Another camera barcode reader is no door.');
    }

    /**
     * A camera barcode reader added through the operation at an area of its own, and set up with a key tied to it,
     * given its type's preset: its id, its key and its area's id.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, key: string, areaId: string}
     */
    private function camera(array $as): array
    {
        $areaId = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $as)->assertStatus(201)->json('id');
        $id = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Camera '.$this->ids->next()->value, 'type' => 'cameraBarcodeReader', 'location' => ['type' => 'area', 'id' => $areaId]], $as)->assertStatus(201)->json('id');

        return ['id' => $id, 'key' => $this->keyFor($id), 'areaId' => $areaId];
    }

    /**
     * A person signed in whose role, every permission of access a role may hold and nothing else, is limited
     * to one area.
     *
     * @param  string  $areaId  The area's id.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId): array
    {
        $signedIn = $this->callers->admin();
        $access = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->area() === Area::Access && $permission->isGrantable()));
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.bin2hex(random_bytes(4)), $access));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($signedIn['person'], $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Area, $areaId)));

        return $signedIn['headers'];
    }

    /**
     * Set a piece's settings through the operation, as a client that read the piece first.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $hardwareId  The piece's id.
     * @param  array<string, mixed>  $values  The settings sent.
     * @return TestResponse<Response>
     */
    private function setSettings(array $as, string $hardwareId, array $values): TestResponse
    {
        $response = $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$hardwareId.'/settings', ['settings' => $values === [] ? new \stdClass : $values], $as);
        $this->app->forgetInstance(SetHardwareSettingsRequest::class);

        return $response;
    }
}
