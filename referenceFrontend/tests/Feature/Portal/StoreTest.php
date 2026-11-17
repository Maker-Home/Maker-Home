<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWait;
use App\Support\Admin\MembershipWords;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\ItemAnswers as S;

/**
 * The member's Store (docs/design.md POR-20, PAY-18, SVC-2, SVC-4, SVC-8, W-20), with the client faked:
 * the card Recurring and the cards Items and Donations from their two reads; each button's words for a
 * price paid once, a recurring price and a donation; buying each, with the price shown before the press,
 * paid by the saved card and back at the Store once paid; a donation of an amount the giver chooses; a
 * member with no saved card sent to the checkout page and brought back; an item with no free unit; End and
 * Stop; the card Recurring on the Billing page; the menu's entry; and each refusal in the API's words.
 */
final class StoreTest extends CheckoutTestCase
{
    /** The words no page of the Store shows a person. */
    private const string NEVER_SHOWN = '/\b(services?|take|takes|taken|taking|took)\b/i';

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * The page that buys the storage tote by the month.
     */
    private static function totePage(): string
    {
        return '/portal/store/'.A::id('tote').'/prices/'.A::id('toteM');
    }

    /**
     * A price of an item, as the contract gives it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $term  `once`, `monthly` or `yearly`.
     * @param  ?int  $cents  Its amount; null where the giver chooses.
     * @return array<string, mixed>
     */
    private static function price(string $word, string $term, ?int $cents): array
    {
        return ['id' => A::id($word), 'term' => $term, 'price' => $cents === null ? null : S::money($cents), 'offered' => true];
    }

    /**
     * An item with no numbered units.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  bool  $donation  Whether it is a donation.
     * @param  list<array<string, mixed>>  $prices  Its prices.
     * @return array<string, mixed>
     */
    private static function unnumbered(string $word, string $name, bool $donation, array $prices): array
    {
        return S::item($word, $name, ['donation' => $donation, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'prices' => $prices,
            'description' => $donation ? 'Keeps the lights on.' : null, 'takenBy' => $donation ? 'anyone' : 'membersInGoodStanding']);
    }

    /**
     * The space fund, a donation given at set amounts, once or monthly, or at an amount the giver chooses.
     *
     * @return array<string, mixed>
     */
    private static function fund(): array
    {
        return self::unnumbered('fund', 'Space fund', true, [self::price('fundOnce', 'once', 500), self::price('fundMonthly', 'monthly', 500),
            self::price('fundAnyOnce', 'once', null), self::price('fundAnyMonthly', 'monthly', null)]);
    }

    /**
     * A monthly gift to the space fund, as a recurring item.
     *
     * @return array<string, mixed>
     */
    private function monthlyGift(): array
    {
        return S::holding('gift', 'signedIn', 'Sample Member', ['item' => ['id' => A::id('fund'), 'name' => 'Space fund', 'donation' => true], 'unit' => null,
            'amount' => S::money(1250), 'paidThrough' => S::day('+20 days'), 'nextDueOn' => S::day('+21 days')]);
    }

    /**
     * The member's saved card.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => A::id('method'), 'personId' => $this->personId, 'pluginId' => $this->pluginId, 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false];
    }

    /**
     * Script what a page that buys an item reads.
     *
     * @param  array<string, mixed>  $item  The item.
     * @param  array<string, mixed>  $preview  What buying it would charge.
     * @param  bool  $withMethod  Whether a card is saved.
     */
    private function scriptBuy(array $item, array $preview, bool $withMethod = true): void
    {
        $this->api->answer('GET', '/api/v1/items/'.$item['id'], 200, $item);
        $this->api->answer('POST', $this->person().'/itemTakePreviews', 200, $preview);
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list($withMethod ? [$this->method()] : []));
    }

    /**
     * What paying once, or giving once, charges: no days.
     *
     * @param  int  $total  The total, in cents.
     * @return array<string, mixed>
     */
    private static function oncePreview(int $total): array
    {
        return ['startsOn' => null, 'endsOn' => null, 'freeUnits' => null] + S::preview($total);
    }

    /**
     * Script the Store's two reads.
     *
     * @param  list<array<string, mixed>>  $recurring  The member's recurring items.
     * @param  list<array<string, mixed>>  $items  The items.
     */
    private function scriptStore(array $recurring, array $items): void
    {
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list($recurring));
        $this->api->answer('GET', '/api/v1/items', 200, A::list($items));
    }

    /**
     * The text a person reads on a page: its markup with the tags, the script and the hidden fields left out.
     *
     * @param  string  $html  The page.
     */
    private static function textOf(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
    }

    public function test_the_store_shows_what_recurs_and_the_items_and_donations_from_its_two_reads(): void
    {
        $this->signInAsMember();
        $this->scriptStore([
            S::holding('holding', 'signedIn', 'Sample Member'),
            $this->monthlyGift(),
            S::holding('gone', 'signedIn', 'Sample Member', ['item' => ['id' => A::id('locker'), 'name' => 'Old locker', 'donation' => false], 'state' => 'ended', 'unitReleasedAt' => A::MOMENT]),
        ], [
            S::item('tote', 'Storage tote', ['description' => 'A tote on the rack.']),
            self::unnumbered('class', 'Laser class fee', false, [self::price('classOnce', 'once', 2500)]),
            S::item('pallet', 'Pallet space', ['freeUnits' => 0]),
            S::item('given', 'Given by admins', ['takenBy' => 'adminsAssign']),
            self::fund(),
        ]);

        $page = $this->get('/portal/store');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Store</span>', self::barOf($page), 'The member\'s menu offers the Store.');
        $this->assertStringContainsString('href="'.url('/portal/store').'"', self::barOf($page));
        $page->assertSeeInOrder(['Recurring', 'Item', 'Unit', 'Amount', 'Term', 'Status', 'Paid through', 'Next charge',
            'Storage tote', '14, Rack B', '$5.00', 'Monthly', 'Active', MembershipWords::day(S::day('+16 days')), MembershipWords::day(S::day('+17 days')), 'End',
            'Space fund', '$12.50', 'Monthly', 'Active', MembershipWords::day(S::day('+20 days')), MembershipWords::day(S::day('+21 days')), 'Stop']);
        $page->assertDontSee('Old locker')->assertDontSee('Given by admins');
        $page->assertSeeInOrder(['Items', 'Storage tote', 'A tote on the rack.', '3 of 10 free', 'Buy for $5.00 a month', 'Buy for $50.00 a year',
            'Laser class fee', 'Buy for $25.00', 'Pallet space', 'Sold out.',
            'Donations', 'Space fund', 'Keeps the lights on.', 'Give $5.00', 'Give $5.00 monthly', 'Amount', 'One time', 'Monthly', 'Give']);
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="storeBuy"'), 'An item with no free unit offers no button.');
        $page->assertSee('href="'.url(self::totePage()).'"', false);
        $page->assertSee('action="'.url('/portal/store/'.A::id('fund').'/gift').'"', false);
        $page->assertSee('value="once" checked', false);
        $this->assertStringNotContainsString('href="'.url('/portal/store').'"', (string) preg_replace('#<header.*?</header>#s', '', (string) $page->getContent()), 'The Store\'s own card Recurring does not link to the Store.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/recurringItems'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/items'));
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/paymentMethods'), 'The page asks nothing it does not draw.');
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf((string) $page->getContent()), $found), 'The Store says '.($found[0] ?? '').'.');
    }

    public function test_a_donation_with_several_amounts_on_one_term_draws_a_button_for_each_in_the_order_answered(): void
    {
        $this->signInAsMember();
        $this->scriptStore([], [self::unnumbered('snacks', 'Snacks for the space', true, [self::price('snackA', 'once', 100), self::price('snackB', 'once', 150),
            self::price('snackC', 'once', 200), self::price('snackD', 'once', 500)])]);

        $page = $this->get('/portal/store');

        $page->assertSeeInOrder(['Snacks for the space', 'Give $1.00', 'Give $1.50', 'Give $2.00', 'Give $5.00']);
        $this->assertSame(4, substr_count((string) $page->getContent(), 'data-testid="storeBuy"'));
        foreach (['snackA', 'snackB', 'snackC', 'snackD'] as $word) {
            $page->assertSee('/prices/'.A::id($word), false);
        }
    }

    public function test_with_nothing_recurring_and_the_items_refused_the_store_says_so_and_draws_the_rest(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/items', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $this->get('/portal/store')->assertOk()->assertSee('You have nothing recurring.')->assertSee('The member system is not answering. Try again in a minute.')
            ->assertDontSee('A developer\'s message the page never shows.')->assertDontSee('data-testid="storeBuy"', false);
    }

    public function test_with_nothing_offered_each_card_says_so(): void
    {
        $this->signInAsMember();
        $this->scriptStore([], []);

        $this->get('/portal/store')->assertSeeInOrder(['You have nothing recurring.', 'Items', 'No items are offered.', 'Donations', 'No donations are offered.']);
    }

    public function test_buying_shows_the_price_the_tax_and_what_is_charged_before_the_press_and_the_card(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage tote'), S::preview(250));

        $page = $this->get(self::totePage());

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Buy', 'Storage tote', '$5.00 a month', 'For', MembershipWords::day(S::day('+0 days')).' to '.MembershipWords::day(S::day('+16 days')),
            'Price', '$2.50', 'Tax', '$0.00', 'Charged now', '$2.50', 'After that', '$5.00 a month', 'Buy and pay $2.50', 'Charged to your Visa ending in 4242.']);
        $this->assertSame(['itemPriceId' => A::id('toteM')], $this->api->callsTo('POST', $this->person().'/itemTakePreviews')[0]['body']);
        foreach (['GET /api/v1/items/'.A::id('tote'), 'POST '.$this->person().'/itemTakePreviews', 'GET '.$this->person().'/paymentMethods'] as $call) {
            [$method, $path] = explode(' ', $call);
            $this->assertCount(1, $this->api->callsTo($method, $path), $call.' is made once.');
        }
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf((string) $page->getContent())));
    }

    public function test_buying_with_the_saved_card_sends_the_key_once_and_is_back_at_the_store_once_paid(): void
    {
        $this->signInAsMember();
        $key = str_repeat('cd', 16);
        $this->api->answer('POST', $this->person().'/itemTakes', 202, ['recurringItem' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => S::charge('ordered', 'signedIn')]);
        $chargeId = A::id('charge');

        $this->post(self::totePage().'/purchases', ['idempotencyKey' => $key])->assertStatus(303)->assertRedirect('/portal/store/charges/'.$chargeId);
        $sent = $this->api->callsTo('POST', $this->person().'/itemTakes')[0];
        $this->assertSame(['itemPriceId' => A::id('toteM')], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);

        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('pending', 'signedIn'));
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('succeeded', 'signedIn'));
        $this->get('/portal/store/charges/'.$chargeId)->assertRedirect('/portal/store');
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));

        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member')], []);
        $this->get('/portal/store')->assertSeeInOrder(['Paid. Thank you. Your receipt is on your Billing page.', 'Recurring', 'Storage tote', '14, Rack B']);
    }

    public function test_an_item_paid_once_shows_no_days_holds_nothing_and_says_it_is_paid(): void
    {
        $this->signInAsMember();
        $item = self::unnumbered('class', 'Laser class fee', false, [self::price('classOnce', 'once', 2500)]);
        $this->scriptBuy($item, self::oncePreview(2500));
        $page = '/portal/store/'.A::id('class').'/prices/'.A::id('classOnce');

        $this->get($page)->assertSeeInOrder(['Laser class fee', '$25.00', 'Price', '$25.00', 'Tax', '$0.00', 'Charged now', '$25.00', '>Buy</button>'], false)
            ->assertDontSee('data-testid="buyDays"', false)->assertDontSee('After that')->assertDontSee('Buy and pay');

        $this->api->answer('POST', $this->person().'/itemTakes', 202, ['recurringItem' => null, 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('classOnce')], $this->api->callsTo('POST', $this->person().'/itemTakes')[0]['body']);
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, S::charge('succeeded', 'signedIn'));
        $this->get('/portal/store/charges/'.A::id('charge'))->assertRedirect('/portal/store');

        $this->scriptStore([], [$item]);
        $this->get('/portal/store')->assertSeeInOrder(['Paid. Thank you.', 'You have nothing recurring.', 'Laser class fee', 'Buy for $25.00'])
            ->assertSee($page, false);
    }

    public function test_a_donation_at_a_set_amount_is_given_with_one_press(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(self::fund(), S::preview(500));
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundMonthly');

        $this->get($page)->assertSeeInOrder(['Give', 'Space fund', '$5.00 a month', 'Charged now', '$5.00', 'After that', '$5.00 a month', 'Give</button>'], false)
            ->assertDontSee('Buy and pay');

        $this->api->answer('POST', $this->person().'/itemTakes', 202, ['recurringItem' => $this->monthlyGift(), 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('fundMonthly')], $this->api->callsTo('POST', $this->person().'/itemTakes')[0]['body']);
    }

    public function test_a_donation_of_an_amount_the_giver_chooses_carries_the_amount_to_each_call(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/gift?term=monthly&amount=12.50')
            ->assertRedirect('/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyMonthly').'?amount=1250');

        $this->scriptBuy(self::fund(), S::preview(1250));
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyMonthly');
        $this->get($page.'?amount=1250')->assertSeeInOrder(['Space fund', '$12.50 a month', 'Charged now', '$12.50', 'Give</button>'], false)
            ->assertSee('name="amount" value="1250"', false);
        $this->assertSame(['itemPriceId' => A::id('fundAnyMonthly'), 'amount' => 1250], $this->api->callsTo('POST', $this->person().'/itemTakePreviews')[0]['body']);

        $this->api->answer('POST', $this->person().'/itemTakes', 202, ['recurringItem' => $this->monthlyGift(), 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'amount' => '1250'])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('fundAnyMonthly'), 'amount' => 1250], $this->api->callsTo('POST', $this->person().'/itemTakes')[0]['body']);
    }

    public function test_a_gift_given_one_time_takes_the_price_paid_once(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/gift?term=once&amount=20')
            ->assertRedirect('/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyOnce').'?amount=2000');
    }

    public function test_an_amount_that_is_none_goes_back_to_the_store_and_says_why(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/gift?term=monthly&amount=lots')->assertRedirect('/portal/store');
        $this->scriptStore([], [self::fund()]);

        $this->get('/portal/store')->assertSee('Enter an amount greater than zero, such as 25.00, with at most 2 decimal places.');
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/itemTakePreviews'));
    }

    public function test_a_price_whose_amount_the_giver_chooses_with_none_given_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyMonthly'))->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/itemTakePreviews'));
    }

    public function test_a_charge_that_failed_says_why_and_that_the_item_was_not_bought(): void
    {
        $this->signInAsMember();
        $chargeId = A::id('charge');
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('failed', 'signedIn', 'payerMustAct'));

        $page = $this->get('/portal/store/charges/'.$chargeId);

        $page->assertSee('Your bank declined the card')->assertSee('You do not have it yet.')->assertDontSee('payerMustAct')->assertSee('href="'.url('/portal/store').'"', false);
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf((string) $page->getContent())));
    }

    public function test_a_charge_still_not_settled_says_so_and_checks_again_by_itself(): void
    {
        $this->signInAsMember();
        $chargeId = A::id('charge');
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('sending', 'signedIn'));

        $this->get('/portal/store/charges/'.$chargeId)->assertOk()->assertSee('data-mh-check-again', false)->assertSee('/assets/checkAgain.js', false)
            ->assertSee('href="'.url('/portal/store/charges/'.$chargeId).'"', false)
            ->assertSee('Your payment is being processed. This page updates by itself in a moment. Do not pay again.');
        $this->assertCount(CheckoutWait::READS, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_a_member_with_no_saved_card_is_sent_to_the_checkout_page_and_brought_back_with_the_amount(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(self::fund(), S::preview(1250), false);
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyOnce');

        $this->get($page.'?amount=1250')->assertSee('You have no saved card. Save one, then come back here.')->assertSee('Save a card')
            ->assertDontSee('data-testid="buyForm"', false)->assertSee('action="'.url($page.'/methodSaves').'"', false);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', $this->person().'/paymentMethodSaves', 201, $this->started(true, 0));

        $this->post($page.'/methodSaves', ['idempotencyKey' => str_repeat('ab', 16), 'amount' => '1250'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['pluginId' => $this->pluginId], CheckoutWayBack::without($this->api->callsTo('POST', $this->person().'/paymentMethodSaves')[0]['body']));
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame($page.'?amount=1250', $kept[$this->checkoutId]['backTo'] ?? null, 'The checkout page comes back to the page that gives it, with the amount.');
        $this->assertSame('Back to the Store', $kept[$this->checkoutId]['backLabel'] ?? null);
    }

    public function test_an_item_with_no_free_unit_says_so_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage tote'), S::preview(250, 0));

        $this->get(self::totePage())->assertSee('Sold out.')->assertDontSee('data-testid="buyForm"', false)->assertDontSee('Save a card');
    }

    public function test_a_purchase_the_api_refuses_shows_its_words_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage tote'));
        $this->api->answer('POST', $this->person().'/itemTakePreviews', 422, A::refusal('notInGoodStanding', 'This item is bought by a member in good standing.'));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get(self::totePage())->assertSee('This item is bought by a member in good standing.')->assertDontSee('data-testid="buyForm"', false);
    }

    public function test_the_last_unit_bought_by_someone_else_first_goes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->person().'/itemTakes', 409, A::refusal('noUnitFree', 'Every unit of this item is taken.'));

        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect(self::totePage());
        $this->scriptBuy(S::item('tote', 'Storage tote'), S::preview(250, 0));

        $this->get(self::totePage())->assertSee('data-testid="refusal" data-code="noUnitFree"', false);
    }

    public function test_one_that_charges_nothing_needs_no_card_and_goes_back_to_the_store_with_the_unit(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage tote'), S::preview(0), false);

        $this->get(self::totePage())->assertSee('Buy</button>', false)->assertDontSee('Save a card')->assertDontSee('Charged to your');
        $this->api->answer('POST', $this->person().'/itemTakes', 202, ['recurringItem' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => null]);
        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/portal/store');
        $this->assertSame('You now have Storage tote. Yours is 14, Rack B.', session('admin.done'));
    }

    public function test_a_price_the_item_is_not_offered_at_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage tote', ['prices' => [S::term('toteM', 'monthly', 500, false)]]));

        $this->get(self::totePage())->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/itemTakePreviews'));
    }

    public function test_ending_an_item_says_until_when_it_is_theirs(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$id.'/ending', 200, S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));

        $this->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'store'])->assertRedirect('/portal/store');

        $this->assertSame('Storage tote is ended. It is yours until '.MembershipWords::day(S::day('+16 days')).', and you will not be charged for it again.', session('admin.done'));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/recurringItems/'.$id.'/ending'));
    }

    public function test_stopping_a_monthly_gift_from_the_billing_page_goes_back_there(): void
    {
        $this->signInAsMember();
        $id = A::id('gift');
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$id.'/ending', 200, ['state' => 'ended', 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null] + $this->monthlyGift());

        $this->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'payments'])->assertRedirect('/portal/payments');

        $this->assertSame('Space fund is stopped. You will not be charged for it again.', session('admin.done'));
    }

    public function test_the_card_offers_end_for_an_item_and_stop_for_a_donation_each_behind_its_confirm(): void
    {
        $this->signInAsMember();
        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member'), $this->monthlyGift()], []);

        $page = $this->get('/portal/store');

        $page->assertSeeInOrder(['<summary class="btn btn-outline-danger btn-sm">End</summary>', 'End Storage tote?', 'You will not be charged for it again. It is yours until',
            'End</button>', '<summary class="btn btn-outline-danger btn-sm">Stop</summary>', 'Stop Space fund?', 'You will not be charged for it again.', 'Stop</button>'], false);
        $page->assertSee('action="'.url('/portal/store/recurring/'.A::id('gift').'/ending').'"', false)->assertSee('name="from" value="store"', false);
    }

    public function test_one_asked_to_end_says_when_it_ends_and_offers_no_end(): void
    {
        $this->signInAsMember();
        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null])], []);

        $this->get('/portal/store')->assertSee('Ends after '.MembershipWords::day(S::day('+16 days')))->assertDontSee('data-testid="endRecurring"', false);
    }

    public function test_a_recurring_item_of_someone_elses_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$id.'/ending', 404, A::refusal('notFound', 'There is no such recurring item.'));

        $this->from('/portal/store')->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'store'])->assertRedirect('/portal/store');
        $this->scriptStore([], []);

        $this->get('/portal/store')->assertSeeInOrder(['Recurring', 'There is no such recurring item.', 'You have nothing recurring.']);
    }

    public function test_the_billing_page_draws_the_card_recurring_under_the_membership_with_a_link_to_the_store(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->givePaymentsReads();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([$this->monthlyGift()]));

        $page = $this->get('/portal/payments');

        $page->assertSeeInOrder(['Your membership', 'Recurring', 'Store', 'Space fund', '$12.50', 'Monthly', 'Stop']);
        $page->assertSee('class="mh-card__more" href="'.url('/portal/store').'"', false)->assertSee('name="from" value="payments"', false);
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/recurringItems'));
    }

    public function test_a_person_with_no_membership_sees_the_card_recurring_on_the_payments_page(): void
    {
        $this->signInAsMember();
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->answer('GET', $this->person().'/account', 200, ['personId' => $this->personId, 'billingDay' => null, 'nextCharge' => null,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => [], 'legacySubscriptions' => []]);
        $this->api->answer('GET', $this->person().'/invoices', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/payments', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([$this->monthlyGift()]));

        $page = $this->get('/portal/payments');

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Recurring', 'Store', 'Space fund', '$12.50', 'Stop']);
        $page->assertSee('class="mh-card__more" href="'.url('/portal/store').'"', false)->assertSee('name="from" value="payments"', false);
    }

    public function test_the_card_recurring_refused_says_so_in_the_apis_words(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->givePaymentsReads();
        $this->api->answer('GET', $this->person().'/recurringItems', 403, A::refusal('permissionMissing', 'You may not see these recurring items.'));

        $this->get('/portal/payments')->assertOk()->assertSeeInOrder(['Recurring', 'You may not see these recurring items.'])->assertDontSee('You have nothing recurring.');
    }

    public function test_no_view_of_the_store_says_service_or_take_to_a_person(): void
    {
        $views = [...(glob(resource_path('views/portal/store/*.blade.php')) ?: []), resource_path('views/components/recurring.blade.php')];
        $this->assertCount(4, $views);
        foreach ($views as $view) {
            $text = (string) file_get_contents($view);
            $text = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/^\s*@(use|inject)\(.*\)\s*$/m'], '', $text);
            $this->assertSame(0, preg_match(self::NEVER_SHOWN, $text), basename($view).' says service or take.');
        }
    }

    public function test_the_old_address_is_gone_and_the_pages_ask_a_sign_in(): void
    {
        $this->get('/portal/store')->assertRedirect();
        $this->get(self::totePage())->assertRedirect();
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/recurringItems'));
        $this->signInAsMember();
        $this->get('/portal/services')->assertNotFound();
    }
}
