<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\ItemPrice;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on extra items: listItems and readItem for anyone, createItem and changeItem under the permission to
 * manage items (SVC-1, SVC-3, PAY-67).
 */
final class ItemOperationsTest extends ItemsTestCase
{
    use CountsStatements;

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
    }

    public function test_an_item_is_refused_a_price_with_a_currency_a_tax_class_and_a_term_twice(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $body = ['name' => 'Shelf', 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        $before = DB::table('items')->count();

        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'EUR']]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['prices.0.price']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => 6000, 'currency' => 'USD']]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly']]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices.0.price']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'taxClassKey' => $this->pricing->taxClass(['Sales tax' => 75000])->key], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [$body['prices'][0], $body['prices'][0]]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'yearly', 'price' => -1]]], $as)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => []], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['prices']]]);

        $this->assertSame($before, DB::table('items')->count());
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

    public function test_a_page_of_four_items_costs_the_statements_of_one(): void
    {
        $made = function (): string {
            $item = $this->items->item(monthly: 600);
            $this->occupancy->hold($this->items->unit($item));
            $this->items->unit($item);

            return $item->public_id;
        };
        $first = $made();
        // The items are oldest first, and the page starts at the test's first, whatever items earlier tests left.
        $path = $this->pageFrom('/api/v1/items?', $first, []);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.id', $first);
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            $made();
        }

        $this->assertSame([1, 1, 1, 1], array_column((array) $page(4)()->assertJsonCount(4, 'items')->json('items'), 'freeUnits'), 'Each item has prices and units of its own, one of them held.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_caller_who_may_not_manage_items_reads_only_what_is_offered_and_no_tax_class_and_lists_no_price_taken_off(): void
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
        $this->assertSame([$yearly->public_id], collect((array) $whole->json('prices'))->pluck('id')->all(), 'A read gives the prices offered now, to a manager too.');
        $this->assertSame([$monthly->public_id, $yearly->public_id], collect((array) $this->callOperation('GET', '/api/v1/items/'.$offered->public_id.'/prices', headers: $admin)->assertStatus(200)->json('items'))->pluck('id')->all(), 'The list gives a manager the price taken off.');
        $this->assertSame([$yearly->public_id], collect((array) $this->callOperation('GET', '/api/v1/items/'.$offered->public_id.'/prices', headers: $member)->assertStatus(200)->json('items'))->pluck('id')->all(), 'And anyone else those offered.');
        $this->callOperation('GET', '/api/v1/items/'.$withdrawn->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('offered', false);
        $this->assertContains($withdrawn->public_id, collect((array) $this->callOperation('GET', '/api/v1/items?limit=200', headers: $admin)->json('items'))->pluck('id')->all());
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
            ->assertJsonCount(1, 'prices')->assertJsonPath('prices.0.price.amount', 6500)->assertJsonPath('prices.0.offered', true)
            ->assertJsonPath('takenBy', 'adminsAssign')->assertJsonPath('taxClassKey', null)->assertJsonPath('offered', false)->assertJsonPath('numbered', true);
        $this->callOperation('GET', $path.'/prices?offered=false', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.id', $monthly->public_id)->assertJsonPath('items.0.price.amount', 600)->assertJsonPath('items.1.price.amount', 6000)->assertJsonCount(2, 'items');
        $this->callOperation('GET', $path.'/prices', headers: $as)->assertStatus(200)->assertJsonCount(3, 'items');
        $this->callOperation('GET', $path.'/prices?limit=1', headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $monthly->public_id)->assertJsonPath('nextCursor', static fn (mixed $cursor): bool => is_string($cursor));
        $this->callOperation('GET', $path.'/prices')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', $path, ['prices' => [['term' => 'monthly', 'price' => 600]], 'offered' => true], $as)->assertStatus(200)
            ->assertJsonCount(1, 'prices')->assertJsonPath('prices.0.id', $monthly->public_id)->assertJsonPath('prices.0.offered', true)->assertJsonPath('prices.0.price.amount', 600);
        $this->callOperation('GET', $path.'/prices')->assertStatus(200)->assertJsonPath('items.*.id', [$monthly->public_id]);
        $this->callOperation('GET', $path.'/prices?offered=false')->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);

        $this->assertSame(3, $this->stored(ItemPrice::class)->where('item_id', $item->id)->count(), 'A price taken off is kept, and an amount is never changed in place.');
        $entries = $this->auditEntries();
        $this->callOperationFromRead('PATCH', $path, ['name' => $item->name], $as)->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A change that changes nothing writes nothing.');
    }
}
