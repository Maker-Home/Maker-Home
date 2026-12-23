<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemUnit;
use App\Services\Items\ItemUnits;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on the units of extra items: listItemUnits under the permission to view units, and addItemUnit,
 * changeItemUnit and retireItemUnit under the permission to manage them (SVC-1, SVC-12, SVC-14).
 */
final class ItemUnitOperationsTest extends ItemsTestCase
{
    use CountsStatements;

    public function test_a_unit_is_added_audited_and_answered_as_declared(): void
    {
        $item = $this->items->item();
        [$admin, $as] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);

        $response = $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/units', ['number' => 'T-12', 'location' => 'The tote rack'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'itemId', 'number', 'location', 'state', 'clearBy', 'holder', 'retiredAt', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('itemId', $item->public_id)->assertJsonPath('number', 'T-12')->assertJsonPath('location', 'The tote rack')
            ->assertJsonPath('state', 'free')->assertJsonPath('clearBy', null)->assertJsonPath('holder', null)->assertJsonPath('retiredAt', null);
    }

    public function test_a_number_taken_an_item_with_no_units_and_a_number_that_is_not_one_are_refused(): void
    {
        $item = $this->items->item();
        $this->items->unit($item, 'T-7');
        $plain = $this->items->item(numbered: false);
        [, $as] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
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

    public function test_the_units_are_listed_by_place_then_number_and_kept_to_a_place_or_a_state(): void
    {
        $item = $this->items->item();
        $second = $this->items->unit($item, 'B-2');
        $byNumber = $this->app->make(ItemUnits::class)->add($item, 'A-9', 'Rack two');
        $first = $this->app->make(ItemUnits::class)->add($item, 'Z-1', 'Rack one');
        $ten = $this->app->make(ItemUnits::class)->add($item, '10', 'Rack one');
        $two = $this->app->make(ItemUnits::class)->add($item, '2', 'Rack one');
        $last = $this->app->make(ItemUnits::class)->add($item, 'C-3', 'Rack two');
        $this->assertNotInstanceOf(Refusal::class, $byNumber);
        $this->assertNotInstanceOf(Refusal::class, $first);
        $this->assertNotInstanceOf(Refusal::class, $ten);
        $this->assertNotInstanceOf(Refusal::class, $two);
        $this->assertNotInstanceOf(Refusal::class, $last);
        $other = $this->items->unit($this->items->item());
        [, $manager] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$last->public_id, headers: $manager)->assertStatus(200);
        [, $as] = $this->signedIn([Permission::MembersItemUnitView]);

        $page = $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?limit=200', headers: $as)->assertStatus(200);

        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $page->json()));
        $items = collect((array) $page->json('items'));
        $this->assertSame([$two->public_id, $ten->public_id, $first->public_id, $byNumber->public_id, $second->public_id], $items->pluck('id')->all(), 'By place, then by number, a run of digits by its value, the retired left out.');
        $this->assertNotContains($other->public_id, $items->pluck('id')->all());
        $this->assertSame(['free', 'free', 'free', 'free', 'free'], $items->pluck('state')->all());
        $this->assertArrayNotHasKey('held', $items[0]);
        $retired = collect((array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?retired=true', headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame([[$last->public_id, 'outOfUse']], $retired->map(static fn (array $unit): array => [$unit['id'], $unit['state']])->all(), 'The retired ones alone where asked.');
        $this->assertNotNull($retired[0]['retiredAt']);
        $this->assertSame([$byNumber->public_id], collect((array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?location='.rawurlencode('Rack two'), headers: $as)->assertStatus(200)->json('items'))->pluck('id')->all());
        $this->assertSame([$last->public_id], collect((array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?retired=true&location='.rawurlencode('Rack two'), headers: $as)->assertStatus(200)->json('items'))->pluck('id')->all());
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?state=outOfUse', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?state=held', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?held=true', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);
    }

    public function test_a_page_of_four_held_units_costs_the_statements_of_one(): void
    {
        $item = $this->items->item();
        [, $as] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersRecurringItemView]);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units', headers: $as)->assertStatus(200);
        $this->occupancy->hold($this->items->unit($item, 'T-1'));
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(2, 4) as $number) {
            $this->occupancy->hold($this->items->unit($item, 'T-'.$number));
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four units, each held, cost what one does.');
    }

    public function test_a_unit_is_renumbered_and_moved_and_a_number_taken_is_refused(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item, 'A-1');
        $this->items->unit($item, 'A-2');
        [, $as] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);
        $path = '/api/v1/itemUnits/'.$unit->public_id;

        $this->callOperationFromRead('PATCH', $path, ['number' => 'A-3', 'location' => 'The far wall'], $as)->assertStatus(200)
            ->assertJsonPath('unit.number', 'A-3')->assertJsonPath('unit.location', 'The far wall')->assertJsonPath('unit.itemId', $item->public_id);
        $this->callOperationFromRead('PATCH', $path, ['number' => 'a-2'], $as)->assertStatus(409)->assertJsonPath('error.code', 'unitNumberTaken');
        $this->callOperationFromRead('PATCH', $path, ['number' => 'a-3'], $as)->assertStatus(200)->assertJsonPath('unit.number', 'a-3');
        $this->callOperationFromRead('PATCH', $path, ['location' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['location']]]);
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['itemId' => $item->public_id], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemId']]]);
    }

    public function test_a_held_unit_is_not_retired_and_a_retired_one_is_answered_as_it_is(): void
    {
        $item = $this->items->item();
        $held = $this->items->unit($item);
        $this->occupancy->hold($held);
        $unit = $this->items->unit($item);
        [, $as] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit]);

        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$held->public_id, headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'unitHeld');
        $this->assertNull($this->stored(ItemUnit::class)->whereKey($held->id)->value('retired_at'));

        $retired = $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$unit->public_id, headers: $as)->assertStatus(200);
        $this->assertNotNull($retired->json('unit.retiredAt'));
        $entries = $this->auditEntries();
        $this->callOperationFromRead('DELETE', '/api/v1/itemUnits/'.$unit->public_id, headers: $as)->assertStatus(200)->assertJsonPath('unit.retiredAt', $retired->json('unit.retiredAt'));
        $this->assertSame($entries, $this->auditEntries(), 'Retiring a retired unit writes nothing.');
    }
}
