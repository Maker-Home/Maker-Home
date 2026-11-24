<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemUnit;
use Illuminate\Support\Facades\DB;

/**
 * The operations on the units of extra items (docs/design.md SVC-1, SVC-12): listItemUnits under
 * the permission to view units, and addItemUnit, changeItemUnit and retireItemUnit under the
 * permission to manage them, each answered as it declares, refusing a field it does not declare and an id
 * it does not know, never stored along the way.
 */
final class ItemUnitOperationsTest extends ItemsTestCase
{
    public function test_a_unit_is_added_audited_and_answered_as_declared(): void
    {
        $item = $this->items->item();
        [$admin, $as] = $this->signedIn([Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);

        $response = $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/units', ['number' => 'T-12', 'location' => 'The tote rack'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'itemId', 'number', 'location', 'held', 'retiredAt', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('itemId', $item->public_id)->assertJsonPath('number', 'T-12')->assertJsonPath('location', 'The tote rack')
            ->assertJsonPath('held', false)->assertJsonPath('retiredAt', null);
        $entry = DB::table('audit_entries')->where('record_type', 'itemUnit')->where('record_public_id', (string) $response->json('id'))->sole();
        $this->assertSame(['created', $admin->public_id, 'addItemUnit'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_number_taken_an_item_with_no_units_and_a_number_that_is_not_one_are_refused(): void
    {
        $item = $this->items->item();
        $this->items->unit($item, 'T-7');
        $plain = $this->items->item(numbered: false);
        [, $as] = $this->signedIn([Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
        $before = DB::table('item_units')->count();

        $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/units', ['number' => 't-7', 'location' => 'Here'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'unitNumberTaken')->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->callOperation('POST', '/api/v1/items/'.$plain->public_id.'/units', ['number' => 'T-1', 'location' => 'Here'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'itemNotNumbered');
        $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/units', ['number' => "T-8\n", 'location' => 'Here'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/units', ['number' => 'T-8', 'location' => 'Here', 'held' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);

        $this->assertSame($before, DB::table('item_units')->count());
    }

    public function test_units_are_seen_and_managed_only_under_their_permissions_with_a_full_token(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        [, $viewer] = $this->signedIn([Permission::MembersItemUnitView]);
        [, $member] = $this->signedIn();
        $units = '/api/v1/items/'.$item->public_id.'/units';

        $this->callOperation('GET', $units, headers: $viewer)->assertStatus(200);
        $this->callOperation('GET', $units)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', $units, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $units, ['number' => 'V-1', 'location' => 'Here'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/itemUnits/'.$unit->public_id, ['location' => 'Elsewhere'], $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$unit->public_id, headers: $viewer)->assertStatus(403);

        $stored = $this->stored(ItemUnit::class)->whereKey($unit->id)->firstOrFail();
        $this->assertSame(['The sample rack', null], [$stored->location, $stored->retired_at]);
    }

    public function test_an_unknown_item_or_unit_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);

        $unknown = $this->callOperation('GET', '/api/v1/items/'.$this->unknownId()->value.'/units', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('POST', '/api/v1/items/'.$this->unknownId()->value.'/units', ['number' => 'X-1', 'location' => 'Here'], $as)->assertStatus(404)->getContent());
        $this->callOperationFromRead('PATCH', '/api/v1/itemUnits/'.$this->unknownId()->value, ['location' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_units_are_listed_oldest_first_with_whether_each_is_held_and_retired(): void
    {
        $item = $this->items->item();
        $first = $this->items->unit($item);
        $second = $this->items->unit($item);
        $third = $this->items->unit($item);
        $this->occupancy->hold($second);
        $other = $this->items->unit($this->items->item());
        [, $manager] = $this->signedIn([Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$third->public_id, headers: $manager)->assertStatus(200);
        [, $as] = $this->signedIn([Permission::MembersItemUnitView]);

        $page = $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?limit=200', headers: $as)->assertStatus(200);

        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $items = collect((array) $page->json('items'));
        $this->assertSame([$first->public_id, $second->public_id, $third->public_id], $items->pluck('id')->all());
        $this->assertNotContains($other->public_id, $items->pluck('id')->all());
        $this->assertSame([false, true, false], $items->pluck('held')->all());
        $this->assertNull($items[0]['retiredAt']);
        $this->assertNotNull($items[2]['retiredAt']);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?held=true', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);
    }

    public function test_a_unit_is_renumbered_and_moved_and_a_number_taken_is_refused(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item, 'A-1');
        $this->items->unit($item, 'A-2');
        [, $as] = $this->signedIn([Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
        $path = '/api/v1/itemUnits/'.$unit->public_id;

        $this->callOperationFromRead('PATCH', $path, ['number' => 'A-3', 'location' => 'The far wall'], $as)->assertStatus(200)
            ->assertJsonPath('unit.number', 'A-3')->assertJsonPath('unit.location', 'The far wall')->assertJsonPath('unit.itemId', $item->public_id);
        $this->callOperationFromRead('PATCH', $path, ['number' => 'a-2'], $as)->assertStatus(409)->assertJsonPath('error.code', 'unitNumberTaken');
        $this->callOperationFromRead('PATCH', $path, ['number' => 'a-3'], $as)->assertStatus(200)->assertJsonPath('unit.number', 'a-3');
        $this->callOperationFromRead('PATCH', $path, ['location' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['location']]]);
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PATCH', $path, ['itemId' => $item->public_id], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemId']]]);
    }

    public function test_a_held_unit_is_not_retired_and_a_retired_one_is_answered_as_it_is(): void
    {
        $item = $this->items->item();
        $held = $this->items->unit($item);
        $this->occupancy->hold($held);
        $unit = $this->items->unit($item);
        [, $as] = $this->signedIn([Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);

        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$held->public_id, headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'unitHeld');
        $this->assertNull($this->stored(ItemUnit::class)->whereKey($held->id)->value('retired_at'));

        $retired = $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$unit->public_id, headers: $as)->assertStatus(200);
        $this->assertNotNull($retired->json('unit.retiredAt'));
        $entries = $this->auditEntries();
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$unit->public_id, headers: $as)->assertStatus(200)->assertJsonPath('unit.retiredAt', $retired->json('unit.retiredAt'));
        $this->assertSame($entries, $this->auditEntries(), 'Retiring a retired unit writes nothing.');
    }
}
