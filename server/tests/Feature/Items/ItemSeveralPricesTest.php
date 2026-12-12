<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemPrice;
use Illuminate\Support\Facades\DB;

/**
 * An item with several prices on one term (docs/design.md SVC-1, PAY-18): made with several amounts on a
 * term, answered once before monthly before yearly and the smaller amount first, refused the same price
 * twice, and changed whole, each price kept by its term and its amount.
 */
final class ItemSeveralPricesTest extends ItemsTestCase
{
    public function test_a_donation_is_made_with_three_amounts_given_once_and_one_monthly_answered_in_order(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $response = $this->callOperation('POST', '/api/v1/items', [
            'name' => 'Snacks',
            'donation' => true,
            'prices' => [['term' => 'monthly', 'price' => 300], ['term' => 'once', 'price' => null], ['term' => 'once', 'price' => 200], ['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 150]],
            'numbered' => false,
            'takenBy' => 'anyone',
            'gracePeriodSeconds' => 0,
        ], $as)->assertStatus(201);

        $this->assertSame([['once', 100], ['once', 150], ['once', 200], ['once', null], ['monthly', 300]], array_map(
            static fn (array $price): array => [$price['term'], $price['price']['amount'] ?? null], (array) $response->json('prices')));
        $this->assertCount(5, array_unique(array_column((array) $response->json('prices'), 'id')));
    }

    public function test_the_same_amount_twice_on_a_term_and_any_amount_twice_are_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $body = ['name' => 'Snacks', 'donation' => true, 'numbered' => false, 'takenBy' => 'anyone', 'gracePeriodSeconds' => 0];
        $before = DB::table('items')->count();

        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'once', 'price' => 150], ['term' => 'monthly', 'price' => 150], ['term' => 'once', 'price' => 150]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.prices', 'Each amount is given once on a term.');
        $this->callOperation('POST', '/api/v1/items', [...$body, 'prices' => [['term' => 'once', 'price' => null], ['term' => 'once', 'price' => null]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.prices', 'A term has Any amount once at most.');
        $item = $this->items->donation(once: 100, monthly: 300);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['prices' => [['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 100]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['prices']]]);

        $this->assertSame($before + 1, DB::table('items')->count());
        $this->assertSame(2, $this->stored(ItemPrice::class)->where('item_id', $item->id)->where('offered', true)->count());
    }

    public function test_a_change_keeps_the_prices_it_names_takes_one_off_adds_one_and_writes_nothing_when_the_same(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $made = $this->callOperation('POST', '/api/v1/items', [
            'name' => 'Snacks', 'donation' => true, 'numbered' => false, 'takenBy' => 'anyone', 'gracePeriodSeconds' => 0,
            'prices' => [['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 150], ['term' => 'monthly', 'price' => 300]],
        ], $as)->assertStatus(201);
        [$one, $oneFifty, $monthly] = array_column((array) $made->json('prices'), 'id');
        $path = '/api/v1/items/'.$made->json('id');

        $changed = $this->callOperationFromRead('PATCH', $path, ['prices' => [['term' => 'monthly', 'price' => 300], ['term' => 'once', 'price' => 500], ['term' => 'once', 'price' => 100]]], $as)->assertStatus(200);
        $this->assertSame([[$one, 100, true], [$oneFifty, 150, false], [null, 500, true], [$monthly, 300, true]], array_map(
            static fn (array $price): array => [in_array($price['id'], [$one, $oneFifty, $monthly], true) ? $price['id'] : null, $price['price']['amount'], $price['offered']],
            (array) $changed->json('prices')), 'The prices named keep their ids, the one left out is kept off offer, the new one is added.');

        $entries = DB::table('audit_entries')->count();
        $this->callOperationFromRead('PATCH', $path, ['prices' => [['term' => 'once', 'price' => 100], ['term' => 'monthly', 'price' => 300], ['term' => 'once', 'price' => 500]]], $as)->assertStatus(200);
        $this->assertSame($entries, DB::table('audit_entries')->count(), 'The list the item already has writes nothing.');
        $this->assertSame(4, DB::table('item_prices')->where('item_id', DB::table('items')->where('public_id', $made->json('id'))->value('id'))->count());

        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonCount(3, 'prices');
    }
}
