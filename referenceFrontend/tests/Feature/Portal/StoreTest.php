<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Controllers\Portal\Store\RecurringPage;
use App\Http\Controllers\Portal\Store\ShowStore;
use App\Http\Middleware\AnswerModal;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWait;
use App\Support\Admin\MembershipWords;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\InPlace;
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
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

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
        return ['id' => A::id($word), 'etag' => '"rde6235669ac5d550b21f879facc58bd5"', 'term' => $term, 'price' => $cents === null ? null : S::money($cents), 'offered' => true];
    }

    /**
     * A picture of an item, as the contract gives it.
     *
     * @param  string  $word  Its id's word.
     * @return array<string, mixed>
     */
    private static function picture(string $word): array
    {
        return ['id' => A::id($word), 'type' => 'png', 'sizeBytes' => 2048, 'width' => 400, 'height' => 300];
    }

    /**
     * Where a picture of an item is fetched from on this site.
     *
     * @param  string  $item  The item's id's word.
     * @param  string  $picture  The picture's id's word.
     */
    private static function pictureAddress(string $item, string $picture): string
    {
        return url('/store/pictures/'.A::id($item).'/'.A::id($picture));
    }

    /**
     * An item's page.
     *
     * @param  string  $word  The item's id's word.
     */
    private static function itemPage(string $word): string
    {
        return '/portal/store/'.A::id($word);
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
        return S::holding('gift', 'signedIn', 'Sample Member', ['item' => ['id' => A::id('fund'), 'etag' => '"radf54be8417c62edd2f092524e4b4e15"', 'name' => 'Space fund', 'donation' => true], 'unit' => null,
            'amount' => S::money(1250), 'paidThrough' => S::day('+20 days'), 'nextDueOn' => S::day('+21 days')]);
    }

    /**
     * The member's saved card.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => A::id('method'), 'etag' => '"r76f7fbcb279a98773c3230598e7c186e"', 'personId' => $this->personId, 'plugin' => ['id' => $this->pluginId, 'etag' => '"r721029d8625a0deaea11291ae28b5df0"', 'name' => 'samplePay'], 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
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
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, $preview);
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
     * Script the Store's three reads.
     *
     * @param  list<array<string, mixed>>  $recurring  The member's recurring items.
     * @param  list<array<string, mixed>>  $items  The items.
     * @param  list<array<string, mixed>>  $entries  The member's waitlist entries.
     */
    private function scriptStore(array $recurring, array $items, array $entries = []): void
    {
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list($recurring));
        $this->api->answer('GET', '/api/v1/items', 200, A::list($items));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list($entries));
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

    public function test_the_store_is_two_grids_of_tiles_and_then_what_recurs_from_its_two_reads(): void
    {
        $this->signInAsMember();
        $this->scriptStore([
            S::holding('holding', 'signedIn', 'Sample Member'),
            $this->monthlyGift(),
            S::holding('gone', 'signedIn', 'Sample Member', ['item' => ['id' => A::id('locker'), 'etag' => '"re11acbe687fb043c36c21ecf0569dd81"', 'name' => 'Old locker', 'donation' => false], 'state' => 'ended', 'unitReleasedAt' => A::MOMENT]),
        ], [
            S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.', 'pictures' => [self::picture('totePic'), self::picture('totePic2')]]),
            self::unnumbered('class', 'Laser class fee', false, [self::price('classOnce', 'once', 2500)]),
            S::item('pallet', 'Pallet bay', ['freeUnits' => 0, 'units' => 40, 'pictures' => [self::picture('palletPic')]]),
            S::item('given', 'Given by admins', ['takenBy' => 'adminsAssign']),
            self::fund(),
            self::unnumbered('jar', 'Tip jar', true, [self::price('jarOnce', 'once', null)]),
        ]);

        $page = $this->get('/portal/store');
        $html = (string) $page->getContent();

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Store</span>', self::barOf($page), 'The member\'s menu offers the Store.');
        $this->assertStringContainsString('href="'.url('/portal/store').'"', self::barOf($page));
        $page->assertSeeInOrder(['<h2 class="mh-shop__title" id="itemsTitle">Items</h2>',
            'href="'.url(self::itemPage('tote')).'"', 'src="'.self::pictureAddress('tote', 'totePic').'" width="400" height="300" alt=""', 'Storage bin', '>From $5.00<', '>3 of 10 free<',
            'href="'.url(self::itemPage('class')).'"', 'data-testid="tileNoPicture"', 'Laser class fee', '>$25.00<',
            'href="'.url(self::itemPage('pallet')).'"', 'Pallet bay', '>From $5.00<', '>Sold out<',
            '<h2 class="mh-shop__title" id="donationsTitle">Donations</h2>',
            'href="'.url(self::itemPage('fund')).'"', 'Space fund', '>From $5.00<',
            'href="'.url(self::itemPage('jar')).'"', 'Tip jar', '>Any amount<',
            'Recurring', 'Storage bin', '14, Rack B', '$5.00', 'Monthly', 'Active', 'End', 'Space fund', '$12.50', 'Stop'], false);
        $this->assertSame(5, substr_count($html, 'data-testid="itemTile"'), 'One tile for each item offered.');
        $this->assertStringNotContainsString(A::id('totePic2'), $html, 'A tile shows the first picture alone.');
        $this->assertSame(5, substr_count($html, '<a class="mh-item-tile" href='), 'Each tile is one link.');
        $this->assertStringNotContainsString('loading="lazy"', $html, 'The first row fetches its pictures at once, and the second grid has none.');
        $page->assertDontSee('Old locker')->assertDontSee('Given by admins')->assertDontSee('A tote on the rack.')->assertDontSee('data-testid="storeBuy"', false);
        $this->assertStringNotContainsString('href="'.url('/portal/store').'"', (string) preg_replace('#<header.*?</header>#s', '', $html), 'The Store\'s own card Recurring does not link to the Store.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/recurringItems'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/items'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items/'.A::id('tote').'/pictures/'.A::id('totePic')), 'The browser fetches the pictures, not the page.');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/paymentMethods'), 'The page asks nothing it does not draw.');
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf($html), $found), 'The Store says '.($found[0] ?? '').'.');
    }

    public function test_a_store_with_items_alone_draws_no_heading_for_donations_and_fetches_the_pictures_past_the_first_row_lazily(): void
    {
        $this->signInAsMember();
        $items = [];
        foreach (range(1, 6) as $n) {
            $items[] = ['pictures' => [self::picture('item'.$n.'Pic')]] + self::unnumbered('item'.$n, 'Sample item '.$n, false, [self::price('item'.$n.'Once', 'once', 100 * $n)]);
        }
        $this->scriptStore([], $items);

        $html = (string) $this->get('/portal/store')->assertOk()->getContent();

        $this->assertStringContainsString('id="itemsTitle">Items</h2>', $html);
        $this->assertStringNotContainsString('donationsTitle', $html);
        $this->assertSame(2, substr_count($html, 'loading="lazy"'), 'The four tiles of the first row are fetched at once, the others lazily.');
        $this->assertMatchesRegularExpression('#'.A::id('item5Pic').'" width="400" height="300" alt=""\s+loading="lazy"#', $html);
    }

    public function test_a_tiles_price_line_names_its_one_price_the_smallest_of_several_or_any_amount(): void
    {
        $this->signInAsMember();
        $this->scriptStore([], [
            self::unnumbered('monthly', 'Monthly shelf', false, [self::price('monthlyM', 'monthly', 500)]),
            self::unnumbered('snacks', 'Snacks for the space', true, [self::price('snackB', 'once', 150), self::price('snackA', 'once', 100), self::price('snackAny', 'once', null)]),
            self::unnumbered('jar', 'Tip jar', true, [self::price('jarOnce', 'once', null), self::price('jarMonthly', 'monthly', null)]),
        ]);

        $this->get('/portal/store')->assertSeeInOrder(['Monthly shelf', 'data-testid="tilePrice">$5.00 a month<', 'Snacks for the space', 'data-testid="tilePrice">From $1.00<',
            'Tip jar', 'data-testid="tilePrice">Any amount<'], false);
    }

    public function test_an_items_page_shows_its_picture_its_words_and_a_button_for_each_price_to_the_page_that_buys_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.', 'pictures' => [self::picture('totePic')]]));

        $page = $this->get(self::itemPage('tote'));
        $html = (string) $page->getContent();

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['href="'.url('/portal/store').'"', 'Store', '<h1', 'Storage bin',
            'src="'.self::pictureAddress('tote', 'totePic').'" width="400" height="300" alt="Storage bin"', 'A tote on the rack.', '3 of 10 free',
            'href="'.url(self::totePage()).'"', 'Buy for $5.00 a month', 'href="'.url('/portal/store/'.A::id('tote').'/prices/'.A::id('toteY')).'"', 'Buy for $50.00 a year'], false);
        $this->assertStringNotContainsString('data-testid="itemPictureChoice"', $html, 'One picture offers no other to choose.');
        $this->assertSame(2, substr_count($html, 'data-testid="storeBuy"'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/items/'.A::id('tote')), 'The page reads the item once.');
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf($html), $found), 'The item\'s page says '.($found[0] ?? '').'.');
    }

    public function test_an_item_with_three_pictures_shows_the_one_chosen_by_its_address_and_the_others_as_links(): void
    {
        $this->signInAsMember();
        $item = S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2'), self::picture('pic3')]]);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, $item);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, $item);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, $item);

        $first = (string) $this->get(self::itemPage('tote'))->getContent();
        $this->assertMatchesRegularExpression('#class="mh-item-pictures__shown" src="'.preg_quote(self::pictureAddress('tote', 'pic1'), '#').'"#', $first);
        $this->assertSame(3, substr_count($first, 'data-testid="itemPictureChoice"'));
        $this->assertStringContainsString('href="'.url(self::itemPage('tote')).'?picture=3"', $first);
        $this->assertStringContainsString('alt="Storage bin, picture 2"', $first);

        $second = (string) $this->get(self::itemPage('tote').'?picture=2')->getContent();
        $this->assertMatchesRegularExpression('#class="mh-item-pictures__shown" src="'.preg_quote(self::pictureAddress('tote', 'pic2'), '#').'"#', $second);
        $this->assertMatchesRegularExpression('#mh-item-pictures__other--shown" href="'.preg_quote(url(self::itemPage('tote')), '#').'\?picture=2"\s+aria-current="true"#', $second);

        $none = (string) $this->get(self::itemPage('tote').'?picture=9')->getContent();
        $this->assertMatchesRegularExpression('#class="mh-item-pictures__shown" src="'.preg_quote(self::pictureAddress('tote', 'pic1'), '#').'"#', $none, 'A picture it does not have shows the first.');
    }

    public function test_a_donations_page_offers_give_for_each_amount_in_order_and_an_amount_the_giver_chooses(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $page = $this->get(self::itemPage('fund'));

        $page->assertSeeInOrder(['Space fund', 'Keeps the lights on.', '>Give $5.00</a>', '>Give $5.00 monthly</a>', 'Amount', 'One time', 'Monthly', '>Give</button>'], false);
        $page->assertSee('href="'.url('/portal/store/'.A::id('fund').'/prices/'.A::id('fundMonthly')).'"', false)
            ->assertSee('action="'.url('/portal/store/'.A::id('fund').'/gift').'"', false)->assertSee('value="once" checked', false)
            ->assertDontSee('data-testid="itemPictures"', false);
    }

    public function test_a_donation_with_several_amounts_on_one_term_draws_a_button_for_each_in_the_order_answered(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('snacks'), 200, self::unnumbered('snacks', 'Snacks for the space', true, [self::price('snackA', 'once', 100),
            self::price('snackB', 'once', 150), self::price('snackC', 'once', 200), self::price('snackD', 'once', 500)]));

        $page = $this->get(self::itemPage('snacks'));

        $page->assertSeeInOrder(['Snacks for the space', 'Give $1.00', 'Give $1.50', 'Give $2.00', 'Give $5.00']);
        $this->assertSame(4, substr_count((string) $page->getContent(), 'data-testid="storeBuy"'));
        foreach (['snackA', 'snackB', 'snackC', 'snackD'] as $word) {
            $page->assertSee('/prices/'.A::id($word), false);
        }
    }

    public function test_a_numbered_item_sold_out_says_so_on_its_page_and_offers_no_button(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('pallet'), 200, S::item('pallet', 'Pallet bay', ['freeUnits' => 0]));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list([]));

        $this->get(self::itemPage('pallet'))->assertOk()->assertSee('data-testid="storeNoneFree">Sold out<', false)->assertDontSee('data-testid="storeBuy"', false);
    }

    public function test_an_item_the_store_does_not_offer_is_not_found_and_one_refused_shows_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('given'), 200, S::item('given', 'Given by admins', ['takenBy' => 'adminsAssign']));
        $this->api->answer('GET', '/api/v1/items/'.A::id('gone'), 404, A::refusal('notFound', 'There is no such item.'));

        $this->get(self::itemPage('given'))->assertNotFound();
        $this->get(self::itemPage('gone'))->assertNotFound()->assertSee('There is no such item.');
    }

    public function test_the_page_that_buys_leads_back_to_the_items_page(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(250));

        $this->get(self::totePage())->assertSee('class="mh-page-header__back" href="'.url(self::itemPage('tote')).'"', false);
    }

    public function test_a_picture_is_passed_on_to_a_member_as_to_anyone_with_its_type_and_kept_for_a_year(): void
    {
        $this->signInAsMember();
        $path = '/api/v1/items/'.A::id('tote').'/pictures/'.A::id('totePic');
        $this->api->answerFile('GET', $path, "\x89PNG\r\n\x1a\nsample", 'image/png', 'picture.png');

        $answer = $this->get('/store/pictures/'.A::id('tote').'/'.A::id('totePic'))->assertOk();

        $this->assertSame("\x89PNG\r\n\x1a\nsample", $answer->getContent());
        $answer->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->assertCount(1, $this->api->callsTo('GET', $path));
    }

    public function test_a_picture_the_api_refuses_or_that_is_no_picture_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote').'/pictures/'.A::id('totePic'), 404, A::refusal('notFound', 'There is no such item.'));
        $this->api->answerFile('GET', '/api/v1/items/'.A::id('tote').'/pictures/'.A::id('page'), '<html></html>', 'text/html', 'page.html');

        $this->get('/store/pictures/'.A::id('tote').'/'.A::id('totePic'))->assertNotFound()->assertDontSee('There is no such item.');
        $this->get('/store/pictures/'.A::id('tote').'/'.A::id('page'))->assertNotFound()->assertDontSee('<html></html>', false);
    }

    public function test_with_nothing_recurring_and_the_items_refused_the_store_says_so_and_draws_the_rest(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/items', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list([]));

        $this->get('/portal/store')->assertOk()->assertSee('You have nothing recurring.')->assertSee('The member system is not answering. Try again in a minute.')
            ->assertDontSee('A developer\'s message the page never shows.')->assertDontSee('data-testid="storeBuy"', false);
    }

    public function test_with_nothing_offered_the_store_says_so_in_one_line_and_draws_no_heading(): void
    {
        $this->signInAsMember();
        $this->scriptStore([], []);

        $this->get('/portal/store')->assertSeeInOrder(['Nothing is offered in the Store.', 'You have nothing recurring.'])
            ->assertDontSee('itemsTitle', false)->assertDontSee('donationsTitle', false);
    }

    public function test_buying_shows_the_price_and_what_is_charged_before_the_press_and_the_card_and_no_tax_where_there_is_none(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(250));

        $page = $this->get(self::totePage());

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Buy', 'Storage bin', '$5.00 a month', 'For', MembershipWords::day(S::day('+0 days')).' to '.MembershipWords::day(S::day('+16 days')),
            'Price', '$2.50', 'Charged now', '$2.50', 'After that', '$5.00 a month', 'Buy and pay $2.50', 'Charged to your Visa ending in 4242.']);
        $page->assertDontSee('data-testid="buyTax"', false)->assertDontSee('>Tax<', false)->assertDontSee('$0.00');
        $page->assertSeeInOrder(['data-testid="buyForm"', 'name="shownTotal" value="250 USD"', 'Buy and pay $2.50'], false);
        $this->assertSame(['itemPriceId' => A::id('toteM')], $this->api->callsTo('POST', $this->person().'/recurringItems/previewTake')[0]['body']);
        foreach (['GET /api/v1/items/'.A::id('tote'), 'POST '.$this->person().'/recurringItems/previewTake', 'GET '.$this->person().'/paymentMethods'] as $call) {
            [$method, $path] = explode(' ', $call);
            $this->assertCount(1, $this->api->callsTo($method, $path), $call.' is made once.');
        }
        $this->assertSame(0, preg_match(self::NEVER_SHOWN, self::textOf((string) $page->getContent())));
    }

    public function test_buying_with_credit_shows_it_below_what_is_charged_and_the_press_pays_and_sends_what_is_due(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), ['creditApplied' => S::money(100), 'amountDue' => S::money(150)] + S::preview(250));

        $this->get(self::totePage())->assertSeeInOrder(['Charged now', '$2.50', 'Credit', '−$1.00', 'You pay', '$1.50', 'name="shownTotal" value="150 USD"', 'Buy and pay $1.50'], false);
    }

    public function test_buying_what_the_credit_covers_asks_no_card_and_a_buy_with_no_credit_draws_none(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), ['creditApplied' => S::money(250), 'amountDue' => S::money(0)] + S::preview(250), withMethod: false);
        $this->get(self::totePage())->assertSeeInOrder(['Credit', '−$2.50', 'You pay', '$0.00', 'name="shownTotal" value="0 USD"', '>Buy</button>'], false)
            ->assertDontSee('data-testid="buyNoCard"', false)->assertDontSee('data-testid="buyCard"', false);
    }

    public function test_buying_where_tax_is_charged_shows_the_tax_between_the_price_and_what_is_charged(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), ['tax' => S::money(15), 'total' => S::money(265)] + S::preview(250));

        $this->get(self::totePage())->assertSeeInOrder(['Price', '$2.50', 'Tax', '<dd class="col-5 text-end" data-testid="buyTax">$0.15</dd>', 'Charged now', '$2.65'], false);
    }

    public function test_buying_with_the_saved_card_sends_the_key_once_and_is_back_at_the_store_once_paid(): void
    {
        $this->signInAsMember();
        $key = str_repeat('cd', 16);
        $this->api->answer('POST', $this->person().'/recurringItems/take', 202, ['recurringItem' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => S::charge('ordered', 'signedIn')]);
        $chargeId = A::id('charge');

        $this->post(self::totePage().'/purchases', ['idempotencyKey' => $key, 'shownTotal' => '250 USD'])->assertStatus(303)->assertRedirect('/portal/store/charges/'.$chargeId);
        $sent = $this->api->callsTo('POST', $this->person().'/recurringItems/take')[0];
        $this->assertSame(['itemPriceId' => A::id('toteM'), 'expectedTotal' => S::money(250)], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);

        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('pending', 'signedIn'));
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('succeeded', 'signedIn'));
        $this->get('/portal/store/charges/'.$chargeId)->assertRedirect('/portal/store');
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));

        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member')], []);
        $this->get('/portal/store')->assertSeeInOrder(['Paid. Thank you. Your receipt is on your Billing page.', 'Recurring', 'Storage bin', '14, Rack B']);
    }

    public function test_an_item_paid_once_shows_no_days_holds_nothing_and_says_it_is_paid(): void
    {
        $this->signInAsMember();
        $item = self::unnumbered('class', 'Laser class fee', false, [self::price('classOnce', 'once', 2500)]);
        $this->scriptBuy($item, self::oncePreview(2500));
        $page = '/portal/store/'.A::id('class').'/prices/'.A::id('classOnce');

        $this->get($page)->assertSeeInOrder(['Laser class fee', '$25.00', 'Price', '$25.00', 'Charged now', '$25.00', '>Buy</button>'], false)
            ->assertDontSee('data-testid="buyDays"', false)->assertDontSee('data-testid="buyTax"', false)->assertDontSee('After that')->assertDontSee('Buy and pay');

        $this->api->answer('POST', $this->person().'/recurringItems/take', 202, ['recurringItem' => null, 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '2500 USD'])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('classOnce'), 'expectedTotal' => S::money(2500)], $this->api->callsTo('POST', $this->person().'/recurringItems/take')[0]['body']);
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, S::charge('succeeded', 'signedIn'));
        $this->get('/portal/store/charges/'.A::id('charge'))->assertRedirect('/portal/store');

        $this->scriptStore([], [$item]);
        $this->get('/portal/store')->assertSeeInOrder(['Paid. Thank you.', 'Laser class fee', '$25.00', 'You have nothing recurring.']);
        $this->api->answer('GET', '/api/v1/items/'.A::id('class'), 200, $item);
        $this->get(self::itemPage('class'))->assertSee('Buy for $25.00')->assertSee($page, false);
    }

    public function test_a_donation_at_a_set_amount_is_given_with_one_press(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(self::fund(), S::preview(500));
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundMonthly');

        $this->get($page)->assertSeeInOrder(['Give', 'Space fund', '$5.00 a month', 'Charged now', '$5.00', 'After that', '$5.00 a month', 'Give</button>'], false)
            ->assertDontSee('Buy and pay');

        $this->api->answer('POST', $this->person().'/recurringItems/take', 202, ['recurringItem' => $this->monthlyGift(), 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '500 USD'])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('fundMonthly'), 'expectedTotal' => S::money(500)], $this->api->callsTo('POST', $this->person().'/recurringItems/take')[0]['body']);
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
        $this->assertSame(['itemPriceId' => A::id('fundAnyMonthly'), 'amount' => 1250], $this->api->callsTo('POST', $this->person().'/recurringItems/previewTake')[0]['body']);

        $this->api->answer('POST', $this->person().'/recurringItems/take', 202, ['recurringItem' => $this->monthlyGift(), 'charge' => S::charge('ordered', 'signedIn')]);
        $this->post($page.'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'amount' => '1250', 'shownTotal' => '1250 USD'])->assertRedirect('/portal/store/charges/'.A::id('charge'));
        $this->assertSame(['itemPriceId' => A::id('fundAnyMonthly'), 'expectedTotal' => S::money(1250), 'amount' => 1250], $this->api->callsTo('POST', $this->person().'/recurringItems/take')[0]['body']);
    }

    public function test_a_gift_given_one_time_takes_the_price_paid_once(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/gift?term=once&amount=20')
            ->assertRedirect('/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyOnce').'?amount=2000');
    }

    public function test_an_amount_that_is_none_goes_back_to_the_items_page_and_says_why_beside_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/gift?term=monthly&amount=lots')->assertRedirect(self::itemPage('fund'));
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get(self::itemPage('fund'))->assertSeeInOrder(['Amount', 'aria-invalid="true"', 'Enter an amount greater than zero, such as 25.00, with at most 2 decimal places.', '>Give</button>'], false);
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/recurringItems/previewTake'));
    }

    public function test_a_price_whose_amount_the_giver_chooses_with_none_given_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::fund());

        $this->get('/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyMonthly'))->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/recurringItems/previewTake'));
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

        $this->get('/portal/store/charges/'.$chargeId)->assertOk()->assertSee('id="charge" data-mh-part', false)->assertSee('data-mh-read-again-for="'.$chargeId.'"', false)->assertDontSee('checkAgain.js', false)
            ->assertSee('href="'.url('/portal/store/charges/'.$chargeId).'"', false)
            ->assertSee('Your payment is being processed. This page updates by itself in a moment. Do not pay again.');
        $this->assertCount(CheckoutWait::READS, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_a_member_with_no_saved_card_is_sent_to_the_checkout_page_and_brought_back_with_the_amount(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(self::fund(), S::preview(1250), false);
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyOnce');

        $this->get($page.'?amount=1250')->assertSee('You have no saved card. Save one, then come back here.')->assertSee('Add card')
            ->assertDontSee('data-testid="buyForm"', false)->assertSee('action="'.url($page.'/methodSaves').'"', false);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0));

        $this->post($page.'/methodSaves', ['idempotencyKey' => str_repeat('ab', 16), 'amount' => '1250'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['pluginId' => $this->pluginId], CheckoutWayBack::without($this->api->callsTo('POST', $this->person().'/paymentMethods/save')[0]['body']));
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame($page.'?amount=1250', $kept[$this->checkoutId]['backTo'] ?? null, 'The checkout page comes back to the page that gives it, with the amount.');
        $this->assertSame('Back to the Store', $kept[$this->checkoutId]['backLabel'] ?? null);
    }

    public function test_save_a_card_before_buying_draws_and_starts_at_the_plugins_offered_for_recurring_charges_that_save(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(self::fund(), S::preview(1250), false);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->answer('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0));
        $page = '/portal/store/'.A::id('fund').'/prices/'.A::id('fundAnyOnce');

        $this->get($page.'?amount=1250')->assertSee('<legend class="form-label">Pay with</legend>', false)->assertSee('name="pluginId[save]" value="'.$this->pluginId.'" checked', false);
        $this->post($page.'/methodSaves', ['idempotencyKey' => str_repeat('ab', 16), 'amount' => '1250', 'pluginId' => ['save' => A::id('secondPlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['use' => 'recurringCharges'], ['use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame(['pluginId' => A::id('secondPlugin')], CheckoutWayBack::without($this->api->callsTo('POST', $this->person().'/paymentMethods/save')[0]['body']));
    }

    public function test_an_item_with_no_free_unit_says_so_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(250, 0));

        $this->get(self::totePage())->assertSee('Sold out.')->assertDontSee('data-testid="buyForm"', false)->assertDontSee('Add card');
    }

    public function test_a_purchase_the_api_refuses_shows_its_words_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 422, A::refusal('notInGoodStanding', 'This item is bought by a member in good standing.'));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get(self::totePage())->assertSee('This item is bought by a member in good standing.')->assertDontSee('data-testid="buyForm"', false);
    }

    public function test_the_last_unit_bought_by_someone_else_first_goes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->person().'/recurringItems/take', 409, A::refusal('noUnitFree', 'Every unit of this item is taken.'));

        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '250 USD'])->assertRedirect(self::totePage());
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(250, 0));

        $this->get(self::totePage())->assertSee('data-testid="refusal" data-code="noUnitFree"', false);
    }

    public function test_the_press_sends_the_total_the_page_drew_and_a_changed_price_draws_the_page_again_from_a_fresh_preview(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->person().'/recurringItems/take', 409, A::refusal('priceChanged', 'This costs $3.00. Check the amount and try again.'));
        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '250 USD'])->assertStatus(303)->assertRedirect(self::totePage());
        $this->assertSame(['itemPriceId' => A::id('toteM'), 'expectedTotal' => S::money(250)], $this->api->callsTo('POST', $this->person().'/recurringItems/take')[0]['body'], 'The total the page drew is sent.');
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(300));

        $this->get(self::totePage())->assertOk()->assertSeeInOrder(['data-testid="refusal" data-code="priceChanged"', 'This costs $3.00. Check the amount and try again.', 'data-testid="buyItem"', 'Charged now', '$3.00', 'data-testid="buyForm"', 'name="shownTotal" value="300 USD"', 'Buy and pay $3.00'], false);
    }

    public function test_a_press_whose_form_carries_no_total_is_drawn_again_and_nothing_is_bought(): void
    {
        $this->signInAsMember();

        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '2.50'])->assertStatus(303)->assertRedirect(self::totePage());
        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect(self::totePage());
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/recurringItems/take'));
    }

    public function test_one_that_charges_nothing_needs_no_card_and_goes_back_to_the_store_with_the_unit(): void
    {
        $this->signInAsMember();
        $this->scriptBuy(S::item('tote', 'Storage bin'), S::preview(0), false);

        $this->get(self::totePage())->assertSee('Buy</button>', false)->assertDontSee('Add card')->assertDontSee('Charged to your');
        $this->api->answer('POST', $this->person().'/recurringItems/take', 202, ['recurringItem' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => null]);
        $this->post(self::totePage().'/purchases', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '0 USD'])->assertRedirect('/portal/store');
        $this->assertSame('You now have Storage bin. Yours is 14, Rack B.', session('admin.done'));
    }

    public function test_a_price_the_item_is_not_offered_at_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500, false)]]));

        $this->get(self::totePage())->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/recurringItems/previewTake'));
    }

    public function test_ending_an_item_says_until_when_it_is_theirs(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));

        $this->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'store', 'etag' => self::TAG])->assertRedirect('/portal/store');

        $this->assertSame('Storage bin is ended. It is yours until '.MembershipWords::day(S::day('+16 days')).', and you will not be charged for it again.', session('admin.done'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recurringItems/'.$id.'/end'));
    }

    public function test_stopping_a_monthly_gift_from_the_billing_page_goes_back_there(): void
    {
        $this->signInAsMember();
        $id = A::id('gift');
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, ['state' => 'ended', 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null] + $this->monthlyGift());

        $this->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'payments', 'etag' => self::TAG])->assertRedirect('/portal/payments');

        $this->assertSame('Space fund is stopped. You will not be charged for it again.', session('admin.done'));
    }

    public function test_ending_an_item_in_place_redraws_the_card_recurring_on_the_store_with_the_notice(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));

        $this->call('PUT', '/portal/store/recurring/'.$id.'/ending', ['from' => 'store', 'etag' => self::TAG], [], [], InPlace::pressed(ShowStore::RECURRING, url('/portal/store')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/portal/store');
        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null])], []);
        $html = (string) $this->get('/portal/store', InPlace::read(ShowStore::RECURRING))->assertOk()->getContent();

        $card = InPlace::part($html, RecurringPage::PART);
        $this->assertStringContainsString('Ends after '.MembershipWords::day(S::day('+16 days')), $card);
        $this->assertStringNotContainsString('data-testid="endRecurring"', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Storage bin is ended.', $html);
    }

    public function test_the_card_recurring_on_the_billing_page_names_itself_and_what_you_owe(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->givePaymentsReads();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([$this->monthlyGift()]));

        $html = (string) $this->get('/portal/payments')->assertOk()->getContent();

        InPlace::parts($html, ShowPayments::RECURRING);
        $this->assertStringContainsString('data-mh-target="'.ShowPayments::RECURRING.'"', InPlace::part($html, RecurringPage::PART));
    }

    public function test_the_card_offers_end_for_an_item_and_stop_for_a_donation_each_behind_its_confirm(): void
    {
        $this->signInAsMember();
        $this->scriptStore([S::holding('holding', 'signedIn', 'Sample Member'), $this->monthlyGift()], []);

        $page = $this->get('/portal/store');

        $page->assertSeeInOrder(['<summary class="btn btn-outline-danger btn-sm">End</summary>', 'End Storage bin?', 'You will not be charged for it again. It is yours until',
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
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 404, A::refusal('notFound', 'There is no such recurring item.'));

        $this->from('/portal/store')->put('/portal/store/recurring/'.$id.'/ending', ['from' => 'store', 'etag' => self::TAG])->assertRedirect('/portal/store');
        $this->scriptStore([], []);

        $this->get('/portal/store')->assertSeeInOrder(['Recurring', 'There is no such recurring item.', 'You have nothing recurring.']);
    }

    public function test_a_refused_end_in_place_is_drawn_in_the_row_of_its_item(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 404, A::refusal('notFound', 'Storage bin cannot be ended now.'));

        $this->call('PUT', '/portal/store/recurring/'.$id.'/ending', ['from' => 'store', 'recurringItemId' => $id, 'etag' => self::TAG], [], [], InPlace::pressed(ShowStore::RECURRING, url('/portal/store')))
            ->assertRedirect('/portal/store');
        $this->scriptStore([$this->monthlyGift(), S::holding('holding', 'signedIn', 'Sample Member')], []);
        $card = InPlace::part((string) $this->get('/portal/store')->assertOk()->getContent(), RecurringPage::PART);

        $this->assertMatchesRegularExpression('#End Storage bin\?.*?</tr>\s*<tr data-testid="endRefused">.*?Storage bin cannot be ended now\.#s', $card);
        $this->assertSame(1, substr_count($card, 'Storage bin cannot be ended now.'), 'Said once, in the row of its item.');
        $this->assertStringContainsString('name="recurringItemId" value="'.$id.'"', $card);
    }

    public function test_end_sends_its_rows_tag_and_a_change_since_is_drawn_in_its_row_of_the_card_as_it_stands(): void
    {
        $this->signInAsMember();
        $id = A::id('holding');
        $tote = ['etag' => '"r0000000000000000000000000000cafe"'] + S::holding('holding', 'signedIn', 'Sample Member');
        $gift = ['etag' => '"r0000000000000000000000000000f00d"'] + $this->monthlyGift();
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->call('PUT', '/portal/store/recurring/'.$id.'/ending', ['from' => 'store', 'recurringItemId' => $id, 'etag' => $tote['etag']], [], [], InPlace::pressed(ShowStore::RECURRING, url('/portal/store')))
            ->assertRedirect('/portal/store');
        $this->scriptStore([$gift, ['etag' => '"r0000000000000000000000000000beef"', 'amount' => S::money(700)] + $tote], []);
        $card = InPlace::part((string) $this->get('/portal/store')->assertOk()->getContent(), RecurringPage::PART);

        $this->assertSame($tote['etag'], $this->api->callsTo('POST', '/api/v1/recurringItems/'.$id.'/end')[0]['headers']['If-Match'] ?? null);
        $this->assertMatchesRegularExpression('#\$7\.00.*?End Storage bin\?.*?<tr data-testid="endRefused">.*?Someone changed this since you opened it\.#s', $card);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($tote['etag']).'">', $card, 'The row refused keeps the tag it was sent with.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($gift['etag']).'">', $card, 'Every other row carries its own.');
    }

    public function test_the_billing_page_draws_the_card_recurring_under_the_membership_with_a_link_to_the_store(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->givePaymentsReads();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([$this->monthlyGift()]));

        $page = $this->get('/portal/payments');

        $page->assertSeeInOrder(['Your membership', 'Recurring', 'Store', 'Space fund', '$12.50', 'Monthly', 'Stop']);
        $page->assertSee('class="mh-card__more" href="'.url('/portal/store').'"', false)->assertSee('name="from" value="payments"', false);
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/recurringItems'), 'The items come with the person.');
    }

    public function test_a_person_with_no_membership_sees_the_card_recurring_on_the_payments_page(): void
    {
        $this->signInAsMember();
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->answer('GET', $this->person().'/account', 200, ['personId' => $this->personId, 'etag' => '"r2c5b56c1ed31dacefa993effe4121112"', 'billingDay' => null, 'nextCharge' => null,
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
        $this->assertCount(9, $views);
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
