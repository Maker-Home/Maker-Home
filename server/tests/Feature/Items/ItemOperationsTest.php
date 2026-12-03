<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use Illuminate\Support\Facades\DB;

/**
 * The operations on extra items (docs/design.md SVC-1, SVC-3, PAY-67): listItems and readItem,
 * which anyone may call, with the terms and the free units; createItem and changeItem under the
 * permission to manage items, each answered as it declares, refusing a field it does not declare and an
 * id it does not know, never stored along the way.
 */
final class ItemOperationsTest extends ItemsTestCase
{
    public function test_an_item_is_made_with_its_terms_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $response = $this->callOperation('POST', '/api/v1/items', [
            'name' => 'Storage bin',
            'prices' => [['term' => 'yearly', 'price' => 6000], ['term' => 'monthly', 'price' => 600]],
            'numbered' => true,
            'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 1209600,
        ], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'name', 'description', 'donation', 'numbered', 'takenBy', 'gracePeriodSeconds', 'clearDays', 'offered', 'shownInStore', 'prices', 'pictures', 'units', 'freeUnits', 'waitlistLength', 'createdAt', 'updatedAt', 'includedUnits'], array_keys((array) $response->json()), 'A service in its type\'s default tax class leaves the class out.');
        $response->assertJsonPath('name', 'Storage bin')->assertJsonPath('numbered', true)->assertJsonPath('takenBy', 'membersInGoodStanding')
            ->assertJsonPath('offered', true)->assertJsonPath('units', 0)->assertJsonPath('freeUnits', 0)
            ->assertJsonPath('prices.0.term', 'monthly')->assertJsonPath('prices.0.price', ['amount' => 600, 'currency' => 'USD'])
            ->assertJsonPath('prices.1.term', 'yearly')->assertJsonPath('prices.1.price', ['amount' => 6000, 'currency' => 'USD']);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'item')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createItem'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'itemPrice')->where('operation_id', 'createItem')->whereIn('record_public_id', [(string) $response->json('prices.0.id'), (string) $response->json('prices.1.id')])->count());
    }

    public function test_an_item_is_refused_a_price_with_a_currency_a_tax_class_and_a_term_twice(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $body = ['name' => 'Shelf', 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        $before = DB::table('items')->count();

        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'EUR']]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['prices.0.price']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => 6000, 'currency' => 'USD']]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices.0.price']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'taxClassKey' => $this->pricing->taxClass(['Sales tax' => 75000])->key], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [$body['prices'][0], $body['prices'][0]]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => -1]]], $as)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => []], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices']]]);

        $this->assertSame($before, DB::table('items')->count());
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $before = DB::table('items')->count();

        $this->callOperation('POST', '/api/v1/items', ['name' => 'Shelf', 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0, 'freeUnits' => 9], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['freeUnits']]]);
        $item = $this->items->item();
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['numbered' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['numbered']]]);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'?detail=all')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);

        $this->assertSame($before + 1, DB::table('items')->count());
    }

    public function test_items_are_made_and_changed_only_under_their_permission_with_a_full_token(): void
    {
        $item = $this->items->item();
        [, $member] = $this->signedIn();
        $body = ['name' => 'Cubby', 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        // Counted before and after, since a test of another folder that shares the run's database may have left an item of that name.
        $lockers = DB::table('items')->where('name', 'Cubby')->count();

        $this->callOperation('POST', '/api/v1/items', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/items', $body, $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['name' => 'Taken over'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($lockers, DB::table('items')->where('name', 'Cubby')->count());
        $this->assertSame($item->name, $this->stored(Item::class)->whereKey($item->id)->value('name'));
    }

    public function test_a_new_item_sent_twice_with_one_key_is_made_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $name = 'Sample item '.$this->unknownId()->value;
        $body = ['name' => $name, 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        $headers = [...$as, 'Idempotency-Key' => 'item-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', '/api/v1/items', $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/items', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, DB::table('items')->where('name', $name)->count());
    }

    public function test_anyone_reads_the_items_with_their_terms_and_free_units_and_nothing_is_stored(): void
    {
        $item = $this->items->item(monthly: 600);
        $this->items->unit($item);
        $held = $this->items->unit($item);
        $this->occupancy->hold($held);
        $plain = $this->items->item(numbered: false);
        [, $member] = $this->signedIn();

        $read = $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->assertStatus(200);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $read->assertJsonPath('units', 2)->assertJsonPath('freeUnits', 1)->assertJsonPath('prices.0.term', 'monthly')->assertJsonPath('prices.0.offered', true);
        $this->callOperation('GET', '/api/v1/items/'.$plain->public_id, headers: $member)->assertStatus(200)->assertJsonPath('units', null)->assertJsonPath('freeUnits', null);

        $page = $this->callOperation('GET', '/api/v1/items?limit=200')->assertStatus(200);
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $page->json()));
        $ids = collect((array) $page->json('items'))->pluck('id')->all();
        $this->assertLessThan(array_search($plain->public_id, $ids, true), array_search($item->public_id, $ids, true));
        $this->callOperation('GET', '/api/v1/items?cursor=madeUp')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_a_caller_who_may_not_manage_items_reads_only_what_is_offered_and_no_tax_class(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $offered = $this->items->item(monthly: 600, taxClassKey: $class->key);
        $monthly = $this->items->term($offered, PlanTerm::Monthly);
        $yearly = $this->items->term($offered, PlanTerm::Yearly);
        $withdrawn = $this->items->item(taxClassKey: $class->key);
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$offered->public_id, ['prices' => [['term' => 'yearly', 'price' => 6000]]], $admin)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$withdrawn->public_id, ['offered' => false], $admin)->assertStatus(200);
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/items/'.$this->unknownId()->value)->assertStatus(404);

        foreach ([[], $member] as $as) {
            $read = $this->callOperation('GET', '/api/v1/items/'.$offered->public_id, headers: $as)->assertStatus(200);
            $this->assertArrayNotHasKey('taxClassKey', (array) $read->json());
            $this->assertSame([$yearly->public_id], collect((array) $read->json('prices'))->pluck('id')->all());
            $this->callOperation('GET', '/api/v1/items/'.$withdrawn->public_id, headers: $as)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.item.edit');
            $items = collect((array) $this->callOperation('GET', '/api/v1/items?limit=200', headers: $as)->assertStatus(200)->json('items'));
            $this->assertNotContains($withdrawn->public_id, $items->pluck('id')->all());
            $listed = $items->firstWhere('id', $offered->public_id);
            $this->assertIsArray($listed);
            $this->assertArrayNotHasKey('taxClassKey', $listed);
            $this->assertSame([$yearly->public_id], collect((array) $listed['prices'])->pluck('id')->all());
        }

        $whole = $this->callOperation('GET', '/api/v1/items/'.$offered->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('taxClassKey', $class->key);
        $this->assertSame([$monthly->public_id, $yearly->public_id], collect((array) $whole->json('prices'))->pluck('id')->all());
        $this->callOperation('GET', '/api/v1/items/'.$withdrawn->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('offered', false);
        $this->assertContains($withdrawn->public_id, collect((array) $this->callOperation('GET', '/api/v1/items?limit=200', headers: $admin)->json('items'))->pluck('id')->all());
    }

    public function test_an_unknown_item_is_not_found_to_anyone(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $unknown = $this->callOperation('GET', '/api/v1/items/'.$this->unknownId()->value)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/items/notAnId')->assertStatus(404)->getContent());
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$this->unknownId()->value, ['name' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_change_sets_what_is_sent_takes_off_a_length_left_out_and_keeps_its_row(): void
    {
        $item = $this->items->item(monthly: 600);
        $monthly = $this->items->term($item, PlanTerm::Monthly);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $path = '/api/v1/items/'.$item->public_id;
        $this->callOperationFromRead('PATCH', $path, ['taxClassKey' => $class->key], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);

        $this->callOperationFromRead('PATCH', $path, ['prices' => [['term' => 'yearly', 'price' => 6500]], 'takenBy' => 'adminsAssign', 'offered' => false], $as)->assertStatus(200)
            ->assertJsonPath('prices.0.id', $monthly->public_id)->assertJsonPath('prices.0.offered', false)->assertJsonPath('prices.0.price.amount', 600)
            ->assertJsonPath('prices.1.price.amount', 6000)->assertJsonPath('prices.1.offered', false)
            ->assertJsonPath('prices.2.price.amount', 6500)->assertJsonPath('prices.2.offered', true)
            ->assertJsonPath('takenBy', 'adminsAssign')->assertJsonPath('taxClassKey', null)->assertJsonPath('offered', false)->assertJsonPath('numbered', true);
        $this->callOperationFromRead('PATCH', $path, ['prices' => [['term' => 'monthly', 'price' => 600]]], $as)->assertStatus(200)
            ->assertJsonPath('prices.0.id', $monthly->public_id)->assertJsonPath('prices.0.offered', true)->assertJsonPath('prices.0.price.amount', 600)
            ->assertJsonPath('prices.1.offered', false)->assertJsonPath('prices.2.offered', false);
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PATCH', $path, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);

        $this->assertSame(3, $this->stored(ItemPrice::class)->where('item_id', $item->id)->count(), 'A price taken off is kept, and an amount is never changed in place.');
        $entries = $this->auditEntries();
        $this->callOperationFromRead('PATCH', $path, ['name' => $item->name], $as)->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A change that changes nothing writes nothing.');
    }
}
