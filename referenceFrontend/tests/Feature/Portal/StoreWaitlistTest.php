<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Store\ShowStore;
use App\Http\Controllers\Portal\Store\ShowStoreItem;
use App\Http\Middleware\AnswerModal;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * An item's waitlist in the member's Store (docs/design.md SVC-10, POR-20), with the client faked: the page
 * of an item whose every unit is taken, for a person with no entry, one waiting and one offered a unit;
 * Join the waitlist, Leave the waitlist and No thanks, each sent in place and as a plain form, back to the
 * page they were pressed on; the Store's card Offered to you; each refusal drawn beside its press; the
 * presses offered to a member with no role, since the read of who is calling lists no waitlist permission; an item with a unit free drawn as before;
 * the page that buys a unit offered, which Buy it leads to, drawing its press from the server's count for
 * the person, and refusing a member with no offer in the server's words; and the calls each page makes
 * when it opens.
 */
final class StoreWaitlistTest extends CheckoutTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** The words no page of the Store shows a person, as the Store's own tests hold them. */
    private const string NEVER_SHOWN = '/\b(services?|take|takes|taken|taking|took)\b/i';

    /** When the offer of the tests runs out. */
    private const string EXPIRES = '2030-01-18T09:30:00Z';

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * The page of the pallet space.
     */
    private static function palletPage(): string
    {
        return '/portal/store/'.A::id('pallet');
    }

    /**
     * Sign the member in, holding these permissions through a role.
     *
     * @param  list<string>  $permissions  The permissions they hold.
     */
    private function signIn(array $permissions = []): void
    {
        $this->signInAsMember([], [], $permissions);
    }

    /**
     * An entry of the member's on a waitlist, as the contract gives it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $state  `waiting`, `offered`, `accepted`, `left` or `closed`.
     * @param  string  $itemWord  Its item's id's word.
     * @param  string  $itemName  Its item's name.
     * @return array<string, mixed>
     */
    private function entry(string $word, string $state, string $itemWord = 'pallet', string $itemName = 'Pallet bay'): array
    {
        return ['id' => A::id($word), 'etag' => '"r4a3558f214e1f51799acbee9fe9cac7a"', 'item' => ['id' => A::id($itemWord), 'etag' => '"r0a566229894cd1e4573b2a7edef154be"', 'name' => $itemName, 'donation' => false], 'person' => ['id' => $this->personId, 'etag' => '"rfa1cc82027be072ce23be7f740469488"', 'name' => 'Sample Member'],
            'state' => $state, 'position' => $state === 'waiting' ? 3 : null, 'offerExpiresAt' => $state === 'offered' ? self::EXPIRES : null,
            'createdAt' => A::MOMENT, 'endedAt' => in_array($state, ['waiting', 'offered'], true) ? null : A::MOMENT, 'recurringItemId' => null, 'offersMissed' => 0];
    }

    /**
     * Script the page of the pallet space, every unit taken unless said, and the member's entries.
     *
     * @param  list<array<string, mixed>>  $entries  The member's entries.
     * @param  int  $free  How many units are free.
     */
    private function scriptPallet(array $entries, int $free = 0): void
    {
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => $free, 'waitlistLength' => count($entries)]));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list($entries));
    }

    /**
     * The member's saved card, as the contract gives it.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => A::id('method'), 'etag' => '"r0b09454a144ca7bad34748e48e91ef47"', 'personId' => $this->personId, 'plugin' => ['id' => $this->pluginId, 'etag' => '"rf0e9a500b061094cea3147754be02ba0"', 'name' => 'samplePay'], 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false];
    }

    /**
     * Script the page that buys the pallet space by the month: the item with no unit free, the preview
     * with the units free to this person, and their saved card.
     *
     * @param  int  $freeToThem  How many units the preview says are free to the person.
     */
    private function scriptBuyPallet(int $freeToThem): void
    {
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => 0, 'waitlistLength' => 1]));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, S::preview(500, $freeToThem));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));
    }

    /**
     * Script the Store's three reads, with nothing offered on its shelves.
     *
     * @param  list<array<string, mixed>>  $entries  The member's entries.
     */
    private function scriptStore(array $entries): void
    {
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin')]));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list($entries));
    }

    /**
     * Assert that a page, or a part of one, shows a person none of the words the Store never says: the
     * text a person reads, with the tags, the scripts and the hidden fields left out.
     *
     * @param  string  $html  The page or the part.
     */
    private static function assertSaysNoNeverShownWord(string $html): void
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $html)), ENT_QUOTES | ENT_HTML5);
        self::assertSame(0, preg_match(self::NEVER_SHOWN, $text, $found), 'The page says '.($found[0] ?? '').'.');
    }

    /**
     * The part of the item's page that the waitlist's presses redraw.
     *
     * @param  string  $html  The page.
     */
    private static function waitlist(string $html): string
    {
        return InPlace::part($html, ShowStoreItem::WAITLIST);
    }

    public function test_with_no_entry_the_page_says_sold_out_and_offers_join_with_its_key_in_place(): void
    {
        $this->signIn();
        $this->scriptPallet([$this->entry('old', 'left'), $this->entry('other', 'waiting', 'tote', 'Storage bin')]);

        $html = (string) $this->get(self::palletPage())->assertOk()->getContent();
        $part = self::waitlist($html);

        self::assertSaysNoNeverShownWord($html);
        $this->assertStringContainsString('data-testid="storeNoneFree">Sold out<', $part);
        $this->assertStringContainsString('action="'.url('/portal/store/'.A::id('pallet').'/waitlistEntries').'" data-mh-target="'.ShowStoreItem::WAITLIST.'"', $part);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $part);
        $this->assertStringContainsString('>Join the waitlist</button>', $part);
        $this->assertStringNotContainsString('data-testid="storeBuy"', $part);
    }

    public function test_waiting_the_page_says_the_place_and_offers_leave_behind_its_confirm(): void
    {
        $this->signIn();
        $this->scriptPallet([$this->entry('wait', 'waiting')]);

        $html = (string) $this->get(self::palletPage())->assertOk()->getContent();
        $part = self::waitlist($html);

        self::assertSaysNoNeverShownWord($html);
        $this->assertStringContainsString('You are number 3 on the waitlist.', $part);
        $this->assertStringContainsString('data-mh-target="'.ShowStoreItem::WAITLIST.'"', $part);
        $this->assertMatchesRegularExpression('#Leave the waitlist</summary>.*?Leave the waitlist\?.*?action="'.preg_quote(url('/portal/store/waitlistEntries/'.A::id('wait')), '#').'".*?name="_method" value="DELETE".*?name="from" value="'.A::id('pallet').'".*?You lose your place in line\..*?Leave the waitlist</button>#s', $part);
        $this->assertStringNotContainsString('Join the waitlist', $part);
        $this->assertStringNotContainsString('turnedDown', $part);
    }

    public function test_offered_the_page_says_until_when_draws_the_price_buttons_and_offers_no_thanks(): void
    {
        $this->signIn();
        $this->scriptPallet([$this->entry('offer', 'offered')]);

        $html = (string) $this->get(self::palletPage())->assertOk()->getContent();
        $part = self::waitlist($html);

        self::assertSaysNoNeverShownWord($html);
        $this->assertStringContainsString('A unit is held for you until <time datetime="'.self::EXPIRES.'">', $part);
        $this->assertSame(2, substr_count($part, 'data-testid="storeBuy"'));
        $this->assertStringContainsString('href="'.url('/portal/store/'.A::id('pallet').'/prices/'.A::id('palletM')).'"', $part);
        $this->assertMatchesRegularExpression('#No thanks</summary>.*?Turn down this unit\?.*?It is offered to the next person, and you leave the waitlist\..*?No thanks</button>#s', $part);
        $this->assertStringContainsString('name="turnedDown" value="1"', $part);
        $this->assertStringNotContainsString('Leave the waitlist', $part);
    }

    public function test_join_sends_its_key_and_redraws_the_part_with_its_done_line(): void
    {
        $this->signIn();
        $key = str_repeat('ab', 16);
        $this->api->answer('POST', $this->person().'/itemWaitlistEntries', 201, $this->entry('wait', 'waiting'));

        $this->call('POST', self::palletPage().'/waitlistEntries', ['idempotencyKey' => $key], [], [], InPlace::pressed(ShowStoreItem::WAITLIST, url(self::palletPage())))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::palletPage());
        $sent = $this->api->callsTo('POST', $this->person().'/itemWaitlistEntries')[0];
        $this->assertSame(['itemId' => A::id('pallet')], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);

        $this->scriptPallet([$this->entry('wait', 'waiting')]);
        $html = (string) $this->get(self::palletPage(), InPlace::read(ShowStoreItem::WAITLIST))->assertOk()->getContent();
        self::assertSaysNoNeverShownWord($html);
        $this->assertStringContainsString('You are number 3 on the waitlist.', self::waitlist($html));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You are on the waitlist.', $html);
    }

    public function test_join_as_a_plain_form_goes_back_to_the_items_page(): void
    {
        $this->signIn();
        $this->api->answer('POST', $this->person().'/itemWaitlistEntries', 201, $this->entry('wait', 'waiting'));

        $this->post(self::palletPage().'/waitlistEntries', ['idempotencyKey' => str_repeat('cd', 16)])->assertStatus(303)->assertRedirect(self::palletPage());
        $this->assertSame('You are on the waitlist.', session('admin.done'));
    }

    public function test_leave_calls_leave_and_comes_back_to_the_items_page_in_place_and_as_a_plain_form(): void
    {
        $this->signIn();
        $id = A::id('wait');
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 200, $this->entry('wait', 'left'));
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 200, $this->entry('wait', 'left'));
        $form = ['from' => A::id('pallet'), 'itemWaitlistEntryId' => $id, 'idempotencyKey' => str_repeat('ef', 16), 'etag' => self::TAG];

        $this->call('DELETE', '/portal/store/waitlistEntries/'.$id, $form, [], [], InPlace::pressed(ShowStoreItem::WAITLIST, url(self::palletPage())))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::palletPage());
        $this->scriptPallet([$this->entry('wait', 'left')]);
        $html = (string) $this->get(self::palletPage(), InPlace::read(ShowStoreItem::WAITLIST))->assertOk()->getContent();
        self::assertSaysNoNeverShownWord($html);
        $this->assertStringContainsString('Join the waitlist', self::waitlist($html));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You left the waitlist.', $html);

        $this->delete('/portal/store/waitlistEntries/'.$id, $form)->assertStatus(303)->assertRedirect(self::palletPage());
        $this->assertCount(2, $this->api->callsTo('DELETE', '/api/v1/itemWaitlistEntries/'.$id));
    }

    public function test_no_thanks_on_the_store_calls_leave_and_comes_back_to_the_store_in_place_and_as_a_plain_form(): void
    {
        $this->signIn();
        $id = A::id('offer');
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 200, $this->entry('offer', 'left'));
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 200, $this->entry('offer', 'left'));
        $form = ['from' => 'store', 'itemWaitlistEntryId' => $id, 'turnedDown' => '1', 'idempotencyKey' => str_repeat('ef', 16), 'etag' => self::TAG];

        $this->call('DELETE', '/portal/store/waitlistEntries/'.$id, $form, [], [], InPlace::pressed(ShowStore::OFFERS, url('/portal/store')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/portal/store');
        $this->scriptStore([$this->entry('offer', 'left')]);
        $html = (string) $this->get('/portal/store', InPlace::read(ShowStore::OFFERS))->assertOk()->getContent();
        self::assertSaysNoNeverShownWord($html);
        $this->assertStringNotContainsString('Offered to you', InPlace::part($html, ShowStore::OFFERS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You turned down the unit.', $html);

        $this->delete('/portal/store/waitlistEntries/'.$id, $form)->assertStatus(303)->assertRedirect('/portal/store');
        $this->assertSame('You turned down the unit.', session('admin.done'));
        $this->assertCount(2, $this->api->callsTo('DELETE', '/api/v1/itemWaitlistEntries/'.$id));
    }

    public function test_no_thanks_on_the_items_page_comes_back_to_it_with_its_done_line(): void
    {
        $this->signIn();
        $id = A::id('offer');
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 200, $this->entry('offer', 'left'));

        $this->delete('/portal/store/waitlistEntries/'.$id, ['from' => A::id('pallet'), 'itemWaitlistEntryId' => $id, 'turnedDown' => '1', 'etag' => self::TAG])->assertRedirect(self::palletPage());
        $this->assertSame('You turned down the unit.', session('admin.done'));
    }

    public function test_the_store_draws_offered_to_you_first_for_each_offer_and_no_card_without_one(): void
    {
        $this->signIn();
        $this->scriptStore([$this->entry('offer', 'offered'), $this->entry('wait', 'waiting', 'tote', 'Storage bin')]);

        $html = (string) $this->get('/portal/store')->assertOk()->getContent();

        self::assertSaysNoNeverShownWord($html);
        $card = InPlace::part($html, ShowStore::OFFERS);
        $this->assertSame(1, substr_count($card, 'data-testid="storeOffer"'));
        $this->assertStringContainsString('A unit of Pallet bay is held for you until <time datetime="'.self::EXPIRES.'">', $card);
        $this->assertStringContainsString('href="'.url(self::palletPage()).'" data-testid="storeOfferItem">Buy it</a>', $card);
        $this->assertMatchesRegularExpression('#No thanks</summary>.*?data-mh-target="'.ShowStore::OFFERS.'".*?name="from" value="store".*?name="turnedDown" value="1"#s', $card);
        $this->assertLessThan(strpos($html, 'data-testid="storeItems"'), strpos($html, 'Offered to you'));

        $this->drawAfresh();
        $this->signIn();
        $this->scriptStore([$this->entry('wait', 'waiting', 'tote', 'Storage bin')]);
        $empty = InPlace::part((string) $this->get('/portal/store')->assertOk()->getContent(), ShowStore::OFFERS);
        $this->assertStringNotContainsString('Offered to you', $empty);
    }

    public function test_each_no_thanks_on_the_store_carries_a_key_of_its_own(): void
    {
        $this->signIn();
        $this->scriptStore([$this->entry('offer', 'offered'), $this->entry('offer2', 'offered', 'tote', 'Storage bin')]);

        preg_match_all('/name="idempotencyKey" value="([0-9a-f]{32})"/', InPlace::part((string) $this->get('/portal/store')->getContent(), ShowStore::OFFERS), $keys);

        $this->assertCount(2, array_unique($keys[1]));
    }

    public function test_join_refused_as_a_unit_freed_meanwhile_is_drawn_in_the_part_with_the_price_buttons(): void
    {
        $this->signIn();
        $this->api->answer('POST', $this->person().'/itemWaitlistEntries', 409, A::refusal('itemNotFull', 'A unit of this item is free. Buy it instead.'));

        $this->call('POST', self::palletPage().'/waitlistEntries', ['idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(ShowStoreItem::WAITLIST, url(self::palletPage())))
            ->assertRedirect(self::palletPage());
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => 1]));
        $part = self::waitlist((string) $this->get(self::palletPage())->assertOk()->getContent());

        $this->assertStringContainsString('data-code="itemNotFull"', $part);
        $this->assertSame(2, substr_count($part, 'data-testid="storeBuy"'));
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/itemWaitlistEntries'));
    }

    public function test_join_refused_by_a_rule_is_drawn_beside_join(): void
    {
        foreach (['notInGoodStanding' => 'You can join the waitlist once your membership is in good standing.', 'itemNotNumbered' => 'This item has no units to wait for.'] as $code => $words) {
            $this->drawAfresh();
            $this->signIn();
            $this->api->answer('POST', $this->person().'/itemWaitlistEntries', 422, A::refusal($code, $words));
            $this->post(self::palletPage().'/waitlistEntries', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect(self::palletPage());
            $this->scriptPallet([]);

            $part = self::waitlist((string) $this->get(self::palletPage())->assertOk()->getContent());

            $this->assertMatchesRegularExpression('#data-code="'.$code.'".*?'.preg_quote($words, '#').'.*?Join the waitlist#s', $part);
        }
    }

    public function test_a_refused_read_of_the_entries_offers_join(): void
    {
        $this->signIn();
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => 0]));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 403, A::refusal('permissionMissing', 'You may not see these entries.', [], 'members.itemWaitlistEntry.view'));

        $part = self::waitlist((string) $this->get(self::palletPage())->assertOk()->getContent());

        $this->assertStringContainsString('data-testid="storeNoneFree">Sold out<', $part);
        $this->assertStringContainsString('>Join the waitlist</button>', $part);
    }

    public function test_leave_refused_is_drawn_in_the_part_and_no_thanks_refused_in_its_row_on_the_store(): void
    {
        $this->signIn();
        $id = A::id('offer');
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 404, A::refusal('notFound', 'There is no such waitlist entry.'));
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 404, A::refusal('notFound', 'There is no such waitlist entry.'));

        $this->delete('/portal/store/waitlistEntries/'.$id, ['from' => A::id('pallet'), 'itemWaitlistEntryId' => $id, 'etag' => self::TAG])->assertRedirect(self::palletPage());
        $this->scriptPallet([$this->entry('offer', 'offered')]);
        $this->assertStringContainsString('There is no such waitlist entry.', self::waitlist((string) $this->get(self::palletPage())->getContent()));

        $this->call('DELETE', '/portal/store/waitlistEntries/'.$id, ['from' => 'store', 'itemWaitlistEntryId' => $id, 'turnedDown' => '1', 'etag' => self::TAG], [], [], InPlace::pressed(ShowStore::OFFERS, url('/portal/store')))
            ->assertRedirect('/portal/store');
        $this->scriptStore([$this->entry('offer2', 'offered', 'tote', 'Storage bin'), $this->entry('offer', 'offered')]);
        $card = InPlace::part((string) $this->get('/portal/store')->getContent(), ShowStore::OFFERS);
        $this->assertMatchesRegularExpression('#A unit of Pallet bay.*?data-testid="storeOfferRefused">.*?There is no such waitlist entry\.#s', $card);
        $this->assertSame(1, substr_count($card, 'There is no such waitlist entry.'));
    }

    public function test_leave_sends_the_entrys_tag_and_a_change_since_is_drawn_in_the_part_as_it_stands(): void
    {
        $this->signIn();
        $id = A::id('waiting');
        $entry = ['etag' => '"r0000000000000000000000000000cafe"'] + $this->entry('waiting', 'waiting');
        $this->api->answer('DELETE', '/api/v1/itemWaitlistEntries/'.$id, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->call('DELETE', '/portal/store/waitlistEntries/'.$id, ['from' => A::id('pallet'), 'itemWaitlistEntryId' => $id, 'etag' => $entry['etag']], [], [], InPlace::pressed(ShowStoreItem::WAITLIST, url(self::palletPage())))
            ->assertRedirect(self::palletPage());
        $this->scriptPallet([['etag' => '"r0000000000000000000000000000beef"'] + $this->entry('waiting', 'offered')]);
        $part = self::waitlist((string) $this->get(self::palletPage())->getContent());

        $this->assertSame($entry['etag'], $this->api->callsTo('DELETE', '/api/v1/itemWaitlistEntries/'.$id)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $part);
        $this->assertStringContainsString('data-testid="storeOffered"', $part, 'The part is drawn from the entry as it stands.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($entry['etag']).'">', $part, 'No thanks goes on carrying the tag Leave was sent with.');
    }

    public function test_join_and_no_thanks_are_offered_to_a_member_with_no_role(): void
    {
        $this->signIn([]);
        $this->scriptPallet([]);
        $this->assertStringContainsString('>Join the waitlist</button>', self::waitlist((string) $this->get(self::palletPage())->getContent()));

        $this->drawAfresh();
        $this->signIn([]);
        $this->scriptStore([$this->entry('offer', 'offered')]);
        $this->assertStringContainsString('>No thanks</button>', InPlace::part((string) $this->get('/portal/store')->getContent(), ShowStore::OFFERS));
    }

    public function test_an_item_with_a_unit_free_is_drawn_as_before_and_reads_no_entries(): void
    {
        $this->signIn();
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => 2]));

        $part = self::waitlist((string) $this->get(self::palletPage())->assertOk()->getContent());

        $this->assertSame(2, substr_count($part, 'data-testid="storeBuy"'));
        $this->assertStringContainsString('data-testid="storeFree"', $part);
        $this->assertStringNotContainsString('waitlist', $part);
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/itemWaitlistEntries'));
    }

    public function test_buy_it_leads_to_a_buying_page_that_draws_its_press_for_the_unit_offered(): void
    {
        $this->signIn();
        $this->scriptStore([$this->entry('offer', 'offered')]);
        $this->assertStringContainsString('href="'.url(self::palletPage()).'"', InPlace::part((string) $this->get('/portal/store')->getContent(), ShowStore::OFFERS));
        $this->scriptPallet([$this->entry('offer', 'offered')]);
        $this->assertStringContainsString('href="'.url(self::palletPage().'/prices/'.A::id('palletM')).'"', self::waitlist((string) $this->get(self::palletPage())->getContent()));

        $this->scriptBuyPallet(1);
        $page = $this->get(self::palletPage().'/prices/'.A::id('palletM'))->assertOk();

        $page->assertSee('data-testid="buyForm"', false)->assertDontSee('data-testid="buyNoneFree"', false);
    }

    public function test_a_member_with_no_offer_sees_sold_out_on_the_buying_page_and_a_direct_purchase_refused_charges_nothing(): void
    {
        $this->signIn();
        $buying = self::palletPage().'/prices/'.A::id('palletM');
        $this->scriptBuyPallet(0);
        $this->get($buying)->assertOk()->assertSee('data-testid="buyNoneFree"', false)->assertDontSee('data-testid="buyForm"', false);

        $this->api->answer('POST', $this->person().'/recurringItems/take', 409, A::refusal('offerRanOut', 'The unit held for you was offered to the next person. You are still on the waitlist.'));
        $this->post($buying.'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '0 USD'])->assertStatus(303)->assertRedirect($buying);
        $this->scriptBuyPallet(0);

        $this->get($buying)->assertOk()->assertSee('data-testid="refusal" data-code="offerRanOut"', false)
            ->assertSee('The unit held for you was offered to the next person. You are still on the waitlist.')->assertDontSee('data-testid="buyForm"', false);
        $this->assertCount(1, $this->api->callsTo('POST', $this->person().'/recurringItems/take'));
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/charges'))));
    }

    public function test_each_page_reads_the_entries_once_one_page_of_two_hundred(): void
    {
        $this->signIn();
        $this->scriptPallet([]);
        $this->get(self::palletPage())->assertOk();
        $this->scriptStore([]);
        $this->get('/portal/store')->assertOk();

        $calls = $this->api->callsTo('GET', $this->person().'/itemWaitlistEntries');
        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertSame(['limit' => '200'], $call['query']);
        }
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/items/'.A::id('pallet')));
    }
}
