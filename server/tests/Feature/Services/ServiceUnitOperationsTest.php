<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Services\ServiceUnit;
use Illuminate\Support\Facades\DB;

/**
 * The operations on the units of extra services (docs/design.md SVC-1, SVC-12): listServiceUnits under
 * the permission to view units, and addServiceUnit, changeServiceUnit and retireServiceUnit under the
 * permission to manage them, each answered as it declares, refusing a field it does not declare and an id
 * it does not know, never stored along the way.
 */
final class ServiceUnitOperationsTest extends ServicesTestCase
{
    public function test_a_unit_is_added_audited_and_answered_as_declared(): void
    {
        $service = $this->services->service();
        [$admin, $as] = $this->signedIn([Permission::MembersServiceUnitManage]);

        $response = $this->callOperation('POST', '/api/v1/services/'.$service->public_id.'/units', ['number' => 'T-12', 'location' => 'The tote rack'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'serviceId', 'number', 'location', 'held', 'retiredAt', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('serviceId', $service->public_id)->assertJsonPath('number', 'T-12')->assertJsonPath('location', 'The tote rack')
            ->assertJsonPath('held', false)->assertJsonPath('retiredAt', null);
        $entry = DB::table('audit_entries')->where('record_kind', 'serviceUnit')->where('record_public_id', (string) $response->json('id'))->sole();
        $this->assertSame(['created', $admin->public_id, 'addServiceUnit'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_number_taken_a_service_with_no_units_and_a_number_that_is_not_one_are_refused(): void
    {
        $service = $this->services->service();
        $this->services->unit($service, 'T-7');
        $plain = $this->services->service(numbered: false);
        [, $as] = $this->signedIn([Permission::MembersServiceUnitManage]);
        $before = DB::table('service_units')->count();

        $this->callOperation('POST', '/api/v1/services/'.$service->public_id.'/units', ['number' => 't-7', 'location' => 'Here'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'unitNumberTaken')->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->callOperation('POST', '/api/v1/services/'.$plain->public_id.'/units', ['number' => 'T-1', 'location' => 'Here'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'serviceNotNumbered');
        $this->callOperation('POST', '/api/v1/services/'.$service->public_id.'/units', ['number' => "T-8\n", 'location' => 'Here'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->callOperation('POST', '/api/v1/services/'.$service->public_id.'/units', ['number' => 'T-8', 'location' => 'Here', 'held' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);

        $this->assertSame($before, DB::table('service_units')->count());
    }

    public function test_units_are_seen_and_managed_only_under_their_permissions_with_a_full_token(): void
    {
        $service = $this->services->service();
        $unit = $this->services->unit($service);
        [, $viewer] = $this->signedIn([Permission::MembersServiceUnitView]);
        [, $personal] = $this->signedIn([Permission::MembersServiceUnitView], TokenScope::PersonalToken);
        [, $member] = $this->signedIn();
        $units = '/api/v1/services/'.$service->public_id.'/units';

        $this->callOperation('GET', $units, headers: $viewer)->assertStatus(200);
        $this->callOperation('GET', $units)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', $units, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $units, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $units, ['number' => 'V-1', 'location' => 'Here'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/serviceUnits/'.$unit->public_id, ['location' => 'Elsewhere'], $viewer)->assertStatus(403);
        $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$unit->public_id, headers: $viewer)->assertStatus(403);

        $stored = $this->stored(ServiceUnit::class)->whereKey($unit->id)->firstOrFail();
        $this->assertSame(['The sample rack', null], [$stored->location, $stored->retired_at]);
    }

    public function test_an_unknown_service_or_unit_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MembersServiceUnitView, Permission::MembersServiceUnitManage]);

        $unknown = $this->callOperation('GET', '/api/v1/services/'.$this->unknownId()->value.'/units', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('POST', '/api/v1/services/'.$this->unknownId()->value.'/units', ['number' => 'X-1', 'location' => 'Here'], $as)->assertStatus(404)->getContent());
        $this->callOperation('PATCH', '/api/v1/serviceUnits/'.$this->unknownId()->value, ['location' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_units_are_listed_oldest_first_with_whether_each_is_held_and_retired(): void
    {
        $service = $this->services->service();
        $first = $this->services->unit($service);
        $second = $this->services->unit($service);
        $third = $this->services->unit($service);
        $this->occupancy->hold($second);
        $other = $this->services->unit($this->services->service());
        [, $manager] = $this->signedIn([Permission::MembersServiceUnitManage]);
        $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$third->public_id, headers: $manager)->assertStatus(200);
        [, $as] = $this->signedIn([Permission::MembersServiceUnitView]);

        $page = $this->callOperation('GET', '/api/v1/services/'.$service->public_id.'/units?limit=200', headers: $as)->assertStatus(200);

        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $items = collect((array) $page->json('items'));
        $this->assertSame([$first->public_id, $second->public_id, $third->public_id], $items->pluck('id')->all());
        $this->assertNotContains($other->public_id, $items->pluck('id')->all());
        $this->assertSame([false, true, false], $items->pluck('held')->all());
        $this->assertNull($items[0]['retiredAt']);
        $this->assertNotNull($items[2]['retiredAt']);
        $this->callOperation('GET', '/api/v1/services/'.$service->public_id.'/units?held=true', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);
    }

    public function test_a_unit_is_renumbered_and_moved_and_a_number_taken_is_refused(): void
    {
        $service = $this->services->service();
        $unit = $this->services->unit($service, 'A-1');
        $this->services->unit($service, 'A-2');
        [, $as] = $this->signedIn([Permission::MembersServiceUnitManage]);
        $path = '/api/v1/serviceUnits/'.$unit->public_id;

        $this->callOperation('PATCH', $path, ['number' => 'A-3', 'location' => 'The far wall'], $as)->assertStatus(200)
            ->assertJsonPath('number', 'A-3')->assertJsonPath('location', 'The far wall')->assertJsonPath('serviceId', $service->public_id);
        $this->callOperation('PATCH', $path, ['number' => 'a-2'], $as)->assertStatus(409)->assertJsonPath('error.code', 'unitNumberTaken');
        $this->callOperation('PATCH', $path, ['number' => 'a-3'], $as)->assertStatus(200)->assertJsonPath('number', 'a-3');
        $this->callOperation('PATCH', $path, ['location' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['location']]]);
        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', $path, ['serviceId' => $service->public_id], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['serviceId']]]);
    }

    public function test_a_held_unit_is_not_retired_and_a_retired_one_is_answered_as_it_is(): void
    {
        $service = $this->services->service();
        $held = $this->services->unit($service);
        $this->occupancy->hold($held);
        $unit = $this->services->unit($service);
        [, $as] = $this->signedIn([Permission::MembersServiceUnitManage]);

        $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$held->public_id, headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'unitHeld');
        $this->assertNull($this->stored(ServiceUnit::class)->whereKey($held->id)->value('retired_at'));

        $retired = $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$unit->public_id, headers: $as)->assertStatus(200);
        $this->assertNotNull($retired->json('retiredAt'));
        $entries = $this->auditEntries();
        $this->callOperation('DELETE', '/api/v1/serviceUnits/'.$unit->public_id, headers: $as)->assertStatus(200)->assertJsonPath('retiredAt', $retired->json('retiredAt'));
        $this->assertSame($entries, $this->auditEntries(), 'Retiring a retired unit writes nothing.');
    }
}
