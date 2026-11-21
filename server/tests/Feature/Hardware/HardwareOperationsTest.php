<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Http\Resources\Hardware\HardwareSetUp;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\SourceLimiter;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\StaticSettings;
use Tests\Support\TableText;

/**
 * The operations of the hardware (docs/design.md D38, R586, SEC-10, SEC-59, PRM-14): an admin adds a
 * reader and is shown its set-up code once; the reader hands the code in and is given a key that holds
 * the reader's shape and no other permission, while no person sees the key; a code works once and for
 * ten minutes, a new one takes the place of the last, and anything that is not a working code is not
 * found alike; hardware that is set up, online or offline, is set up again only once revoked; revoking
 * and retiring revoke the key; the list is by name with its filters; the key's summary and who added it
 * are given only to a caller who may see them; and the state read of the key answers its hardware,
 * online.
 */
final class HardwareOperationsTest extends HardwareTestCase
{
    public function test_an_admin_adds_a_reader_and_is_shown_its_set_up_code_once(): void
    {
        $admin = $this->manager();

        $response = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 1', 'type' => 'reader'], $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('hardware.name', 'Laser 1')->assertJsonPath('hardware.type', 'reader')
            ->assertJsonPath('hardware.state', 'notSetUp')->assertJsonPath('hardware.location', null)->assertJsonPath('hardware.key', null)
            ->assertJsonPath('hardware.addedBy.id', $admin['personId'])->assertJsonPath('hardware.lastSeenAt', null)->assertJsonPath('hardware.software', null);
        $this->assertSame(['hardware', 'setUp'], array_keys((array) $response->json()));
        $code = (string) $response->json('setUp.code');
        $this->assertMatchesRegularExpression('/^mhs_[2-9A-HJKMNP-TV-Z]{12}$/', $code);
        $this->assertSame($response->json('setUp.expiresAt'), $response->json('hardware.setUpExpiresAt'));
        $this->assertSame(HardwareSetUp::imageOf($code), $response->json('setUp.qrCode'), 'The added piece\'s code comes with its image too.');
        $this->assertEqualsWithDelta(now()->addMinutes(10)->getTimestamp(), strtotime((string) $response->json('setUp.expiresAt')), 5);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $id = (string) $response->json('hardware.id');
        $this->assertSame(hash('sha256', $code), DB::table('hardware')->where('public_id', $id)->value('set_up_fingerprint'), 'The record keeps the fingerprint alone.');
        $this->assertFalse(TableText::anyHolds(['hardware', 'audit_entries', 'audit_sensitive_values', 'jobs'], substr($code, 4)), 'No table holds the code.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values'], hash('sha256', $code)), 'The trail does not hold even its fingerprint.');
        $this->assertStringNotContainsString($code, (string) $this->callOperation('GET', '/api/v1/hardware/'.$id, headers: $admin['headers'])->assertStatus(200)->getContent());
        $this->assertSame(1, $this->hardwareEntries($id, 'created'));
    }

    public function test_the_reader_hands_its_code_in_and_its_key_holds_the_readers_shape_and_no_other(): void
    {
        $admin = $this->manager();
        $added = $this->addReader($admin['headers'], 'Front door');

        $handedIn = $this->handIn($added['code']);

        $handedIn->assertStatus(201)->assertJsonPath('hardware.id', $added['id'])->assertJsonPath('hardware.state', 'online')
            ->assertJsonPath('hardware.setUpExpiresAt', null)->assertJsonPath('hardware.addedBy', null)->assertJsonPath('hardware.key', null);
        $this->assertSame(['key', 'etag', 'hardware'], array_keys((array) $handedIn->json()));
        $this->assertStringContainsString('no-store', (string) $handedIn->headers->get('Cache-Control'));
        $key = (string) $handedIn->json('key');
        $keys = $this->app->make(IntegrationKeyService::class);
        $record = $keys->liveKeyOf($key);
        $this->assertInstanceOf(IntegrationKey::class, $record);
        $this->assertSame([Permission::AccessCheckStart], $keys->heldBy($record->publicId()), 'It holds the reader\'s shape.');
        $this->assertSame($admin['personId'], $record->made_by_person, 'Whoever started the set-up made it.');
        $this->assertSame(30, $record->heartbeat_interval_seconds, 'The column, read by the quiet announcement, holds the type\'s pace.');
        $this->callOperation('GET', '/api/v1/hardware', headers: $this->withKey($key))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey($key))->assertStatus(403);
        $current = $this->current($key)->assertStatus(200);
        $this->assertSame(['access.check.start'], $current->json('permissionsHeld'));
        $current->assertJsonPath('hardware.id', $added['id'])->assertJsonPath('hardware.state', 'online')->assertJsonPath('hardware.name', 'Front door')
            ->assertJsonPath('hardware.addedBy', null)->assertJsonPath('hardware.key', null)->assertJsonPath('hardware.screen.layout', '');
        $this->assertSame(['etag', 'name', 'permissionsHeld', 'heartbeatIntervalSeconds', 'expiresAt', 'hardware'], array_keys((array) $current->json()));
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertStringNotContainsString($key, (string) $read->getContent(), 'No person is shown the key.');
        $this->assertFalse(TableText::anyHolds(['hardware', 'integration_keys', 'audit_entries', 'audit_sensitive_values', 'jobs'], substr($key, -32)), 'No table holds the key\'s secret.');
    }

    public function test_a_hardware_key_holds_its_shape_whatever_it_was_given_and_is_only_revoked_among_the_keys(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $general = $this->makeKey($admin['headers'], ['access.check.start', 'system.job.view']);
        $reader = $this->reader($admin['headers']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $readerKey = $keys->liveKeyOf($reader['key']);
        $this->assertInstanceOf(IntegrationKey::class, $readerKey);
        // A hardware's key given more than its shape, as no operation gives it, still holds the shape alone.
        DB::transaction(static function () use ($readerKey): void {
            $readerKey->permissions = ['access.check.start', 'system.job.view'];
            $readerKey->save();
        });
        $generalKey = $keys->find($general['id']);
        $this->assertInstanceOf(IntegrationKey::class, $generalKey);

        $this->assertSame([Permission::AccessCheckStart, Permission::SystemJobView], $keys->heldBy($generalKey->publicId()));
        $this->assertSame([Permission::AccessCheckStart], $keys->heldBy($readerKey->publicId()));
        $this->assertSame('hardware', $this->callOperation('GET', '/api/v1/integrationKeys/'.$readerKey->public_id, headers: $admin['headers'])->assertStatus(200)->json('type'));
        $this->callOperation('POST', '/api/v1/integrationKeys/'.$readerKey->public_id.'/replacements', headers: $admin['headers'])->assertStatus(404);
        $this->callOperationFromRead('PATCH', '/api/v1/integrationKeys/'.$readerKey->public_id, ['name' => 'Renamed'], $this->withTagOf('/api/v1/integrationKeys/'.$readerKey->public_id, $admin['headers']))->assertStatus(404);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$readerKey->public_id, headers: $this->withTagOf('/api/v1/integrationKeys/'.$readerKey->public_id, $admin['headers']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked');
    }

    public function test_a_code_works_once_and_for_ten_minutes_and_anything_else_is_not_found_alike(): void
    {
        // The test hands in many wrong codes from one address, more than the failure limit allows.
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::HardwareSetUp), 1000);
        $this->app->instance(SettingsReader::class, $settings);
        $this->app->forgetInstance(SourceLimiter::class);
        $this->app->forgetInstance(FailureLimit::class);
        $admin = $this->manager();
        $first = $this->addReader($admin['headers']);
        $late = $this->addReader($admin['headers']);
        $unknown = $this->handIn('mhs_'.str_repeat('Z', 12))->assertStatus(404);
        $this->assertSame('notFound', $unknown->json('error.code'));

        $this->handIn($first['code'])->assertStatus(201);
        $again = $this->handIn($first['code'])->assertStatus(404);
        $this->travel(10)->minutes();
        $this->travel(1)->seconds();
        $ended = $this->handIn($late['code'])->assertStatus(404);
        $lower = $this->handIn(strtolower($late['code']))->assertStatus(404);
        $bare = $this->handIn(substr($late['code'], 4))->assertStatus(404);

        foreach ([$again, $ended, $lower, $bare] as $answer) {
            $this->assertSame($unknown->json('error'), $answer->json('error'), 'A code used, ended or not in its exact form is answered as one nobody was given.');
        }
        $this->callOperation('GET', '/api/v1/hardware/'.$late['id'], headers: $admin['headers'])->assertJsonPath('state', 'notSetUp')->assertJsonPath('setUpExpiresAt', null);
        $this->handIn('')->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => $late['code'], 'name' => 'x'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_hardware_set_up_online_or_offline_is_not_set_up_until_it_is_revoked_and_a_new_code_takes_the_place_of_the_last(): void
    {
        $admin = $this->manager();
        $added = $this->addReader($admin['headers']);
        $old = (string) $this->handIn($added['code'])->assertStatus(201)->json('key');
        $entries = $this->hardwareEntries($added['id'], 'updated');

        $online = $this->callOperation('POST', '/api/v1/hardware/'.$added['id'].'/setUps', headers: $admin['headers'])->assertStatus(422);
        $this->travel(41)->seconds();
        $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertJsonPath('state', 'offline');
        $offline = $this->callOperation('POST', '/api/v1/hardware/'.$added['id'].'/setUps', headers: $admin['headers'])->assertStatus(422);

        foreach ([$online, $offline] as $refused) {
            $refused->assertJsonPath('error.code', 'alreadySetUp')->assertJsonPath('error.message', 'This hardware is already set up. Revoke it first to set it up again.');
        }
        $this->assertSame($entries, $this->hardwareEntries($added['id'], 'updated'), 'Nothing is written.');
        $this->current($old)->assertStatus(200)->assertJsonPath('hardware.state', 'online');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$added['id'].'/key', headers: $admin['headers'])->assertStatus(200);
        $first = $this->callOperation('POST', '/api/v1/hardware/'.$added['id'].'/setUps', headers: $admin['headers'])->assertStatus(201);
        $this->assertSame(['code', 'expiresAt', 'qrCode'], array_keys((array) $first->json()));
        $image = (string) $first->json('qrCode');
        $this->assertSame(HardwareSetUp::imageOf((string) $first->json('code')), $image, 'The image is the QR code of exactly that text.');
        $this->assertStringStartsWith('<svg ', $image);
        $this->assertDoesNotMatchRegularExpression('/<script|\son[a-z]+=|\sstyle=|href=/i', $image, 'The image holds no script, no style and no link.');
        $this->assertStringNotContainsString((string) $first->json('code'), $image, 'The image draws the code and does not spell it.');
        $second = (string) $this->callOperation('POST', '/api/v1/hardware/'.$added['id'].'/setUps', headers: $admin['headers'])->assertStatus(201)->json('code');

        $this->handIn((string) $first->json('code'))->assertStatus(404);
        $new = (string) $this->handIn($second)->assertStatus(201)->json('key');

        $this->current($old)->assertStatus(401);
        $this->current($new)->assertStatus(200)->assertJsonPath('hardware.id', $added['id']);
        $this->assertSame(2, $this->stored(IntegrationKey::class)->whereIn('hardware_id', $this->stored(Hardware::class)->where('public_id', $added['id'])->select('id'))->count());
    }

    public function test_a_key_reading_its_own_hardware_is_answered_online_and_no_waiting_code_and_a_revoked_key_is_refused(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $retired = $this->reader($admin['headers']);

        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.state', 'online')->assertJsonPath('hardware.setUpExpiresAt', null);
        $this->assertArrayHasKey('setUpExpiresAt', (array) $this->current($reader['key'])->json('hardware'));
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'].'/key', headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);

        foreach ([$reader['key'], $retired['key']] as $key) {
            $this->current($key)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked');
        $this->callOperation('GET', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertJsonPath('state', 'retired');
    }

    public function test_setting_up_and_adding_ask_a_recent_reauthentication_and_a_key_may_do_neither(): void
    {
        $admin = $this->manager();
        $added = $this->addReader($admin['headers']);
        $general = $this->makeKey($this->admin()['headers'], ['system.job.view']);
        $this->reauthentications->given = false;

        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 2', 'type' => 'reader'], $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('POST', '/api/v1/hardware/'.$added['id'].'/setUps', headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertContains([Reauthentication::Recent, 'addHardware', []], $this->reauthentications->asked, 'A standing reauthentication is asked, not one for this call alone.');
        $this->assertContains([Reauthentication::Recent, 'startHardwareSetUp', [$added['id']]], $this->reauthentications->asked);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Laser 2', 'type' => 'reader'], $this->withKey($general['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->handIn($added['code'])->assertStatus(201);
        $this->reauthentications->given = true;
        $second = $this->addReader($admin['headers']);
        $this->callOperation('POST', '/api/v1/hardware/'.$second['id'].'/setUps', headers: $admin['headers'])->assertStatus(201);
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
        $viewer = $this->admin([Area::Access->value => Level::View, Area::Members->value => Level::View]);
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
        foreach ([['PATCH', '', ['name' => 'X']], ['DELETE', '', null], ['POST', '/setUps', null], ['DELETE', '/key', null]] as [$method, $tail, $body]) {
            $this->callOperationFromRead($method, '/api/v1/hardware/'.$b['id'].$tail, $body, $viewer['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');
        }
        $this->callOperation('GET', '/api/v1/hardware', headers: $this->callers->signedIn()['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.view');
        $this->callOperation('GET', '/api/v1/hardware')->assertStatus(401);
    }

    public function test_the_key_is_shown_to_a_caller_who_may_see_keys(): void
    {
        $admin = $this->admin([Area::System->value => Level::View, Area::Access->value => Level::Manage]);
        $reader = $this->reader($admin['headers']);
        $record = $this->app->make(IntegrationKeyService::class)->liveKeyOf($reader['key']);
        $this->assertInstanceOf(IntegrationKey::class, $record);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);

        $this->assertSame(['id' => $record->public_id, 'publicId' => $record->short_code], ApiTestCase::withoutTags($read->json('key')));
    }

    public function test_the_filters_keep_the_type_and_the_states_and_quiet_is_no_filter(): void
    {
        $admin = $this->manager();
        $notSetUp = $this->addReader($admin['headers']);
        $offline = $this->reader($admin['headers']);
        $this->travel(41)->seconds();
        $online = $this->reader($admin['headers']);
        $revoked = $this->reader($admin['headers']);
        $retired = $this->reader($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$revoked['id'].'/key', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'retired');
        $ids = fn (string $query): array => array_column((array) $this->callOperation('GET', '/api/v1/hardware?limit=200&'.$query, headers: $admin['headers'])->assertStatus(200)->json('items'), 'id');
        $mine = [$notSetUp['id'], $online['id'], $offline['id'], $revoked['id'], $retired['id']];

        foreach (['notSetUp' => $notSetUp['id'], 'online' => $online['id'], 'offline' => $offline['id'], 'revoked' => $revoked['id'], 'retired' => $retired['id']] as $state => $id) {
            $this->assertSame([$id], array_values(array_intersect($ids('state='.$state), $mine)), $state);
        }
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

    public function test_revoking_stops_the_key_at_once_and_setting_up_again_brings_it_back(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);

        $revoked = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'].'/key', headers: $admin['headers'])->assertStatus(200);
        $again = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'].'/key', headers: $admin['headers'])->assertStatus(200);

        $revoked->assertJsonPath('state', 'revoked');
        $this->assertSame($revoked->json(), $again->json());
        $this->current($reader['key'])->assertStatus(401);
        $code = (string) $this->callOperation('POST', '/api/v1/hardware/'.$reader['id'].'/setUps', headers: $admin['headers'])->assertStatus(201)->json('code');
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('state', 'revoked');
        $new = (string) $this->handIn($code)->assertStatus(201)->json('key');
        $this->current($new)->assertStatus(200)->assertJsonPath('hardware.state', 'online');
    }

    public function test_retiring_revokes_the_key_ends_a_waiting_code_and_leaves_the_piece_to_be_read_only(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $waiting = $this->addReader($admin['headers']);
        $code = $waiting['code'];
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$waiting['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('setUpExpiresAt', null);

        $retired = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $again = $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);

        $retired->assertJsonPath('state', 'retired')->assertJsonPath('setUpExpiresAt', null);
        $this->assertSame($retired->json(), $again->json());
        $this->current($reader['key'])->assertStatus(401);
        $this->handIn($code)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/hardware/'.$waiting['id'], headers: $admin['headers'])->assertJsonPath('state', 'retired');
        $this->callOperationFromRead('PATCH', '/api/v1/hardware/'.$reader['id'], ['name' => 'Gone'], $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/hardware/'.$reader['id'].'/setUps', headers: $admin['headers'])->assertStatus(404);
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

        foreach ([['GET', '', null], ['PATCH', '', ['name' => 'X']], ['DELETE', '', null], ['POST', '/setUps', null], ['DELETE', '/key', null], ['PUT', '/screen', ['layout' => '', 'values' => []]], ['PUT', '/demonstration', ['name' => 'frontDoor']], ['DELETE', '/demonstration', null]] as [$method, $tail, $body]) {
            $nobody = $this->callOperationFromRead($method, '/api/v1/hardware/'.$this->ids->next()->value.$tail, $body, $admin['headers'])->assertStatus(404);
            $someone = $this->callOperationFromRead($method, '/api/v1/hardware/'.$person->public_id.$tail, $body, $admin['headers'])->assertStatus(404);
            $this->assertSame($nobody->json('error'), $someone->json('error'), $method.$tail);
        }
    }
}
