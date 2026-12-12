<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Models\Items\Item;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a price of an item says of the checkout of a purchase at it (docs/design.md PAY-4, PAY-18): the
 * Store's list and an item's read give, on each price offered and for the caller, the use the checkout
 * asks and whether the purchase saves the card entered, and a purchase then started at that price answers
 * the same. A price paid once saves nothing; a recurring price saves the card entered, unless the person
 * signed in has a saved method, which they keep; a visitor and a key alone are answered as a buyer nobody
 * signed in. A price not offered, a price of an item no purchase at a checkout is opened for (one for
 * members, or with numbered units), and every other answer that carries an item, say nothing of it. A
 * purchase paid once reads no saved method. Whether
 * the person has a saved method is read as often for a long list as for a short one. Money moves, so each case has its test.
 */
final class ItemPriceCheckoutTest extends ItemPurchasesTestCase
{
    public function test_a_price_paid_once_asks_single_payments_and_its_purchase_agrees(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $price = $this->priceId($donation, ItemPriceTerm::Once);

        $this->assertSame(['singlePayments', false], $this->priceCheckoutOf($this->readItem($donation), $price));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($donation, $this->visitor(['itemPriceId' => $price]))));
    }

    public function test_a_monthly_price_to_a_visitor_asks_recurring_charges_and_saves_the_card_and_its_purchase_agrees(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $price = $this->priceId($donation, ItemPriceTerm::Monthly);

        $this->assertSame(['recurringCharges', true], $this->priceCheckoutOf($this->readItem($donation), $price));
        $this->assertSame(['recurringCharges', true], $this->startedCheckout($this->buy($donation, $this->visitor(['itemPriceId' => $price]))));
    }

    public function test_a_monthly_price_to_a_member_with_no_saved_method_saves_the_card_and_its_purchase_agrees(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $price = $this->priceId($donation, ItemPriceTerm::Monthly);
        [, $as] = $this->signedIn(person: $this->people->withSignIn());

        $this->assertSame(['recurringCharges', true], $this->priceCheckoutOf($this->readItem($donation, $as), $price));
        $this->assertSame(['recurringCharges', true], $this->startedCheckout($this->buy($donation, ['itemPriceId' => $price], $as)));
    }

    public function test_a_monthly_price_to_a_member_with_a_saved_method_keeps_it_and_asks_single_payments_and_its_purchase_agrees(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $price = $this->priceId($donation, ItemPriceTerm::Monthly);
        $member = $this->people->withSignIn();
        $this->savedFake($member, $this->plugin);
        [, $as] = $this->signedIn(person: $member);

        $this->assertSame(['singlePayments', false], $this->priceCheckoutOf($this->readItem($donation, $as), $price));
        $this->assertSame(['singlePayments', false], $this->priceCheckoutOf($this->listed($as, $this->pageFrom($donation, $as)), $price, 'items.'));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($donation, ['itemPriceId' => $price], $as)));
        $this->assertSame(['recurringCharges', true], $this->priceCheckoutOf($this->readItem($donation), $price), 'A visitor reading the same price has no saved method.');
    }

    public function test_a_key_alone_is_answered_as_a_visitor_and_its_purchase_agrees(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $price = $this->priceId($donation, ItemPriceTerm::Monthly);
        $key = KeysAlone::make($this->app, $this->people, []);

        $this->assertSame(['recurringCharges', true], $this->priceCheckoutOf($this->readItem($donation, KeysAlone::headers($key)), $price));
        $this->assertSame(['recurringCharges', true], $this->startedCheckout($this->buy($donation, $this->visitor(['itemPriceId' => $price]), KeysAlone::headers($key))));
    }

    public function test_a_price_not_offered_and_an_item_s_write_say_nothing_of_the_checkout(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $monthly = $this->items->term($donation, ItemPriceTerm::Monthly);
        DB::transaction(static function () use ($monthly): void {
            $monthly->offered = false;
            $monthly->save();
        });
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $read = $this->readItem($donation, $admin);
        $this->assertSame([null, null], $this->priceCheckoutOf($read, $monthly->public_id), 'A price not offered says nothing of a checkout.');
        $this->assertSame(['singlePayments', false], $this->priceCheckoutOf($read, $this->priceId($donation, ItemPriceTerm::Once)));
        $made = $this->callOperation('POST', '/api/v1/items', ['name' => 'Yearly tote', 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'anyone', 'gracePeriodSeconds' => 0], $admin)->assertStatus(201);
        $this->assertSame(['id', 'etag', 'term', 'price', 'offered'], array_keys((array) $made->json('prices.0')), 'A write answers no checkout.');
    }

    public function test_an_item_for_members_taken_with_the_saved_method_says_nothing_of_a_checkout(): void
    {
        $item = $this->items->soldOnce(once: 2500, monthly: 700, takenBy: ItemTakenBy::MembersInGoodStanding);
        [, $as] = $this->signedIn(person: $this->people->withSignIn());

        $read = $this->readItem($item, $as);
        foreach ([ItemPriceTerm::Once, ItemPriceTerm::Monthly] as $term) {
            $this->assertSame([null, null], $this->priceCheckoutOf($read, $this->priceId($item, $term)), 'No purchase at a checkout is opened for an item for members.');
        }
    }

    public function test_a_purchase_paid_once_reads_no_saved_method(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $member = $this->people->withSignIn();
        $this->savedFake($member, $this->plugin);
        [, $as] = $this->signedIn(person: $member);

        $this->assertSame(0, $this->savedMethodReadsOf(fn (): mixed => $this->startedCheckout($this->buy($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)], $as))), 'A price paid once saves no card, so the saved method is not read.');
    }

    public function test_the_list_and_the_read_agree(): void
    {
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $member = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $member);

        foreach ([[], $as] as $headers) {
            $listed = $this->listed($headers, $this->pageFrom($donation, $headers));
            $read = $this->readItem($donation, $headers);
            foreach ([ItemPriceTerm::Once, ItemPriceTerm::Monthly] as $term) {
                $price = $this->priceId($donation, $term);
                $this->assertSame($this->priceCheckoutOf($read, $price), $this->priceCheckoutOf($listed, $price, 'items.'));
            }
        }
    }

    public function test_a_saved_method_is_read_for_a_long_list_as_for_a_short_one_and_only_for_a_person_signed_in_where_a_price_recurs(): void
    {
        $once = $this->items->soldOnce(once: 2500, takenBy: ItemTakenBy::Anyone);
        $this->items->soldOnce(once: 2500, monthly: 700, takenBy: ItemTakenBy::Anyone);
        $member = $this->people->withSignIn();
        $this->savedFake($member, $this->plugin);
        [, $as] = $this->signedIn(person: $member);

        $this->assertSame(0, $this->savedMethodReadsOf(fn (): mixed => $this->readItem($once, $as)), 'No price answered recurs, so no saved method is read.');
        $page = $this->pageFrom($once, $as, '?donation=false');
        $few = $this->savedMethodReadsOf(fn (): mixed => $this->listed($as, $page));
        $this->assertGreaterThan(0, $few, 'A person\'s list where a price recurs reads their saved method.');
        for ($made = 0; $made < 20; $made++) {
            $this->items->soldOnce(once: 2500, monthly: 700, takenBy: ItemTakenBy::Anyone);
        }

        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, []));
        $pages = ['person' => $this->pageFrom($once, $as, '?donation=false'), 'visitor' => $this->pageFrom($once, [], '?donation=false'), 'key' => $this->pageFrom($once, $key, '?donation=false')];
        $this->assertSame($few, $this->savedMethodReadsOf(fn (): mixed => $this->listed($as, $pages['person'])), 'A person\'s list reads their saved method as often however many prices recur.');
        $this->assertSame(0, $this->savedMethodReadsOf(fn (): mixed => $this->listed([], $pages['visitor'])), 'A visitor\'s list reads no saved method.');
        $this->assertSame(0, $this->savedMethodReadsOf(fn (): mixed => $this->listed($key, $pages['key'])), 'A key alone reads no saved method.');
    }

    /**
     * Read an item, expecting it.
     *
     * @param  Item  $item  The item.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function readItem(Item $item, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * List the items of the Store, expecting a page.
     *
     * @param  array<string, string>  $headers  Who calls.
     * @param  string  $query  The query.
     * @return TestResponse<Response>
     */
    private function listed(array $headers = [], string $query = '?limit=200'): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/items'.$query, headers: $headers)->assertStatus(200);
    }

    /**
     * The query of one page of the Store's list that holds an item of the test's own and the hundred items
     * made after it, whatever other tests of the run made before it: the list is walked a hundred at a
     * time to the page that holds the item, and that page's cursor is asked for two hundred. The walk is
     * made before any count of what a list reads, so a test counts one call.
     *
     * @param  Item  $item  The test's own item, offered.
     * @param  array<string, string>  $headers  Who calls.
     * @param  string  $filter  The list's filter, starting with `?`.
     */
    private function pageFrom(Item $item, array $headers, string $filter = '?donation=true'): string
    {
        $cursor = null;
        do {
            $query = $filter.'&limit=%d'.($cursor === null ? '' : '&cursor='.$cursor);
            $page = $this->listed($headers, sprintf($query, 100));
            if (in_array($item->public_id, array_column((array) $page->json('items'), 'id'), true)) {
                return sprintf($query, 200);
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->fail('The list holds the item.');
    }

    /**
     * What an answer says of one price's checkout: its use and whether it saves the card, null for each
     * left out.
     *
     * @param  TestResponse<Response>  $response  A read of an item, or a list of items.
     * @param  string  $priceId  The price.
     * @param  ?string  $list  The key of the list of items, where the answer is a list.
     * @return array{0: mixed, 1: mixed}
     */
    private function priceCheckoutOf(TestResponse $response, string $priceId, ?string $list = null): array
    {
        $items = $list === null ? [(array) $response->json()] : (array) $response->json(rtrim($list, '.'));
        foreach ($items as $item) {
            foreach ((array) ($item['prices'] ?? []) as $price) {
                if (is_array($price) && ($price['id'] ?? null) === $priceId) {
                    return [$price['checkoutUse'] ?? null, $price['savesMethod'] ?? null];
                }
            }
        }
        $this->fail('The price is in the answer.');
    }

    /**
     * What a purchase just started says of its checkout.
     *
     * @param  TestResponse<Response>  $started  The answer of startItemPurchase.
     * @return array{0: mixed, 1: mixed}
     */
    private function startedCheckout(TestResponse $started): array
    {
        $started->assertStatus(201);

        return [$started->json('purchase.checkoutUse'), $started->json('purchase.savesMethod')];
    }

    /**
     * How many statements some work runs that read saved payment methods.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function savedMethodReadsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, 'payment_methods')) {
                $count++;
            }
        });
        $work();

        return $count;
    }
}
