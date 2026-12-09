<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Store\ShowItem;
use App\Http\Controllers\Admin\Store\ShowRecurringItem;
use App\Http\Controllers\Admin\Store\ShowUnit;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\MembershipWords;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The admin's Store (docs/design.md SVC-1 to SVC-12, POR-20, PAY-18, W-20 to W-24), with the client faked:
 * the list with each item's type, prices, units and status, the form that adds and edits an item (bought
 * once, recurring with numbered units, a donation of any amount) with its tax class, one item's page with
 * its units, its recurring items and its waitlist, a unit's form and page with retiring it and confirming it
 * was emptied, one recurring item with ending it or stopping a donation, assigning a person an item from
 * their page, each refusal in the API's words, the menu entry, and the words every page keeps.
 */
final class StoreScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** The version tag of a unit as its own read gives it. */
    private const string UNIT_TAG = '"r9a8b7c6d5e4f30211203f4e5d6c7b8a9"';

    /** Every permission of the Store's pages. */
    private const array ALL = ['members.item.create', 'members.item.edit', 'members.itemUnit.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit', 'members.itemWaitlistEntry.view', 'members.recurringItem.view',
        'money.taxTable.view', 'money.taxClass.edit'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward')]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([S::certification('laser', 'Laser engraver')]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote').'/units', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote').'/waitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/recurringItems', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
    }

    /**
     * A donation item.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function donation(array $fields = []): array
    {
        return S::item('fund', 'Tool fund', ['donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'prices' => [['id' => A::id('fundO'), 'etag' => '"r7c1472d78c8d3574fc1b140c367f1048"', 'term' => 'once', 'price' => null, 'offered' => true], ['id' => A::id('fundM'), 'etag' => '"rb0add1eccbdd84268d2e8a65ecd5433f"', 'term' => 'monthly', 'price' => S::money(500), 'offered' => true]], ...$fields]);
    }

    /**
     * A picture of an item, as the contract gives it.
     *
     * @param  string  $word  Its id's word.
     * @return array<string, mixed>
     */
    private static function picture(string $word): array
    {
        return ['id' => A::id($word), 'etag' => '"r8cfd1d69229908c3f71b16f1fe664814"', 'url' => 'https://server.example.org/api/v1/items/'.A::id('tote').'/pictures/'.A::id($word), 'width' => 400, 'height' => 300];
    }

    /**
     * A waitlist entry of the tote.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its person's name.
     * @param  string  $state  Its state.
     * @param  ?int  $position  Its place in line.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $name, string $state, ?int $position): array
    {
        return ['id' => A::id($word), 'etag' => '"r8cfd1d69229908c3f71b16f1fe664814"', 'item' => ['id' => A::id('tote'), 'etag' => '"r1964e897b7e6d3c5b454e2b4656081ed"', 'name' => 'Storage bin', 'donation' => false], 'person' => A::personSummary($word.'P', $name), 'state' => $state,
            'position' => $position, 'offerExpiresAt' => null, 'createdAt' => A::MOMENT, 'endedAt' => null, 'recurringItemId' => null, 'offersMissed' => 0];
    }

    /**
     * Assert that what the main part of a page shows a person says neither service nor take.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function assertStoreWords(TestResponse $page): void
    {
        $content = (string) $page->getContent();
        $start = strpos($content, '<main');
        $end = strpos($content, '</main>');
        self::assertIsInt($start, 'The page has its main part.');
        self::assertIsInt($end, 'The page has its main part.');
        $text = strip_tags(substr($content, $start, $end - $start));
        self::assertDoesNotMatchRegularExpression('/\bservices?\b/i', $text, 'No page of the Store says service.');
        self::assertDoesNotMatchRegularExpression('/\b(take|takes|taking|took)\b/i', $text, 'No page of the Store says take for buying.');
    }

    /**
     * A page's markup without the templates of empty rows (<x-repeater>), which no browser draws.
     *
     * @param  string  $content  The page's markup.
     */
    private static function withoutTemplates(string $content): string
    {
        return (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', $content);
    }

    public function test_with_script_off_add_price_and_remove_send_the_form_back_with_what_was_typed_and_save_nothing(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $fields = ['name' => 'Cubby', 'donation' => '0', 'numbered' => '0', 'takenBy' => 'anyone', 'gracePeriodDays' => '3', 'offered' => '1'];

        $this->post('/admin/store', [...$fields, 'prices' => [['term' => 'monthly', 'amount' => '5']], 'mhRepeater' => 'add prices'])->assertRedirect('/admin/store/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items'), 'Add saves nothing.');
        $form = $this->get('/admin/store/new')->assertOk()->assertDontSee('data-testid="refusal"', false);
        $form->assertSee('value="Cubby"', false)->assertSee('value="3"', false)->assertSee('value="anyone" required checked', false);
        $content = self::withoutTemplates((string) $form->getContent());
        $this->assertSame(2, substr_count($content, 'data-testid="priceRow"'), 'The row typed, and one more.');
        $this->assertMatchesRegularExpression('/id="item-prices-0-amount"\s+name="prices\[0\]\[amount\]"\s+value="5"/', $content);
        $this->assertStringContainsString('id="item-prices-1-amount"', $content);

        $this->post('/admin/store', [...$fields, 'prices' => [['term' => 'monthly', 'amount' => '5'], ['term' => 'yearly', 'amount' => '50']], 'mhRepeater' => 'remove prices 0'],
            InPlace::fromModal(url('/admin/store')))->assertRedirect('/admin/store/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items'), 'Remove saves nothing.');
        $content = self::withoutTemplates((string) $this->get('/admin/store/new')->assertOk()->getContent());
        $this->assertSame(1, substr_count($content, 'data-testid="priceRow"'), 'The row left.');
        $this->assertStringNotContainsString('id="item-prices-0-amount"', $content);
        $this->assertMatchesRegularExpression('/id="item-prices-1-amount"\s+name="prices\[1\]\[amount\]"\s+value="50"/', $content);
    }

    public function test_an_edit_sent_back_for_a_row_keeps_the_tag_it_was_drawn_with(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->fallback('GET', '/api/v1/items/'.$toteId, 200, ['etag' => '"r0000000000000000000000000000beef"'] + S::item('tote', 'Storage bin'));

        $this->patch('/admin/store/'.$toteId, ['name' => 'Big bin', 'prices' => [['term' => 'monthly', 'amount' => '6']], 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '14',
            'etag' => self::TAG, 'mhRepeater' => 'add prices'])->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId));
        $this->get('/admin/store/'.$toteId)->assertOk()->assertSee('value="Big bin"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_the_new_item_is_a_page_with_back_alone_create_its_details_and_prices_and_its_key(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);

        $html = (string) $this->get('/admin/store/new')->assertOk()->getContent();

        $head = InPlace::part($html, 'itemHead');
        $this->assertStringContainsString('href="http://localhost/admin/store" title="Back to Store" data-testid="back"', $head, 'Back alone leads to the Store.');
        $this->assertMatchesRegularExpression('#<button[^>]*form="itemForm"[^>]*data-testid="save"[^>]*>Create</button>#', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A new item has no More.');
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'Nor Discard.');
        $this->assertMatchesRegularExpression('#<form id="itemForm" class="mh-record__form" method="post" data-testid="itemForm"\s+action="http://localhost/admin/store" data-mh-page#', $html, 'Create is sent as a page.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="idempotencyKey" value="[^"]{8,}">#', $html, 'It carries its idempotency key.');
        $this->assertStringContainsString('id="itemDetailsSection"', $html);
        $this->assertStringContainsString('id="itemPricesSection"', $html);
        $this->assertStringNotContainsString('id="itemPicturesSection"', $html, 'A new item has no cards.');
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is no modal.');
    }

    public function test_the_store_lists_each_item_and_donation_with_its_type_prices_units_and_status(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('GET', '/api/v1/items', 200, A::list([
            S::item('tote', 'Storage bin', ['units' => 20]),
            self::donation(['offered' => false]),
        ]));

        $page = $this->get('/admin/store');

        self::assertAdminPage($page);
        self::assertStoreWords($page);
        $page->assertSee('href="http://localhost/admin/store"', false);
        $page->assertSeeInOrder(['<h1', 'Store', 'New item', 'Name', 'Type', 'Prices', 'Units', 'Status', 'Shown in the Store'], false);
        $page->assertSeeInOrder(['Storage bin', 'data-testid="itemType" data-label="Type">Item<', '$5.00 a month, $50.00 a year', 'data-testid="itemUnits" data-label="Units">3 of 20 free<', '>Offered<'], false);
        $page->assertSeeInOrder(['Tool fund', 'data-testid="itemType" data-label="Type">Donation<', 'Any amount one time, $5.00 a month', 'data-testid="itemUnits" data-label="Units">—<', '>Not offered<'], false);
        $page->assertSee('href="http://localhost/admin/store/'.A::id('tote').'?from=%2Fadmin%2Fstore" data-testid="itemName"', false)->assertSee('href="http://localhost/admin/store/new" data-testid="addItem"', false);
        $page->assertDontSee('data-testid="editItem"', false)->assertDontSee('data-mh-target="itemsList"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/items'), 'The page makes one call.');
    }

    public function test_the_list_says_whether_the_store_shows_each_item_and_the_form_ticks_it_as_the_item_has_it(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin'), S::item('blades', 'Spare blades', ['shownInStore' => false])]));

        $list = $this->get('/admin/store')->assertOk();

        $list->assertSeeInOrder(['Shown in the Store', 'Storage bin', 'data-testid="itemShown" data-label="Shown in the Store">Yes<', 'Spare blades', 'data-testid="itemShown" data-label="Shown in the Store">No<'], false);
        $this->api->answer('GET', '/api/v1/items/'.A::id('blades'), 200, S::item('blades', 'Spare blades', ['shownInStore' => false]));
        $form = (string) $this->get('/admin/store/'.A::id('blades'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input type="checkbox" class="form-check-input" id="item-shownInStore" name="shownInStore" value="1"\s+aria-describedby/', $form, 'An item the Store does not show is drawn unticked.');
        $this->assertStringContainsString('Off: it is sold only with a course or an event that lists it.', $form);
    }

    public function test_a_person_who_may_only_see_units_is_drawn_new_item_disabled(): void
    {
        $this->signInHolding(['members.itemUnit.view']);
        $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin')]));

        $page = $this->get('/admin/store')->assertSee('href="http://localhost/admin/store"', false);

        AdminTestCase::assertControlDisabled($page, 'addItem');
    }

    public function test_a_role_without_any_of_the_store_permissions_is_still_led_to_the_store_whose_list_is_public(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));

        $this->get('/admin/documents')->assertSee('href="http://localhost/admin/store"', false);
    }

    public function test_a_refused_list_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('GET', '/api/v1/items', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $this->get('/admin/store')->assertSee('The member system is not answering. Try again in a minute.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_the_new_item_form_asks_every_field_in_order_and_no_currency(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);

        $form = $this->get('/admin/store/new');

        self::assertAdminPage($form);
        self::assertStoreWords($form);
        $form->assertSeeInOrder(['New item', 'Name', 'Description', 'This is a donation', 'A gift, not a sale; it may let the giver choose the amount.', 'Who can buy it', 'Members in good standing',
            'No one; admins assign it', 'Anyone', 'Numbered units', 'Each holder gets a numbered unit, like storage bin 12, by the month or the year.', 'A donation has no numbered units.',
            'Grace period, in days', 'Days after the last paid day before it expires.', 'Offered in the Store', 'Off: no one new can buy it or be assigned it.', 'Prices', 'Term', 'One time', 'Monthly', 'Yearly', 'Amount',
            'Any amount', 'Only for a donation.', 'Remove', '+ Add price', 'Tax class', 'Default', 'Goods (not taxed)', 'Supplies', 'Who advised this tax class',
            'Set for every donation on the Tax rates page.']);
        $form->assertSee('>Create</button>', false);
        $form->assertDontSee('donationSetWhenMade', false)->assertDontSee('numberedSetWhenMade', false);
        $form->assertDontSee('name="currency"', false)->assertDontSee('Prices, in')->assertSee('<legend class="visually-hidden">Prices</legend>', false);
        $form->assertSee('value="membersInGoodStanding" required checked', false)->assertSee('name="donation" value="0" checked', false);
        $content = (string) $form->getContent();
        $this->assertSame(1, substr_count(self::withoutTemplates($content), 'data-testid="priceRow"'), 'A new item has one empty row of prices.');
        $this->assertSame(1, preg_match_all('/<option value="once"\s+data-mh-enabled-when="numbered:0"\s*>One time</', self::withoutTemplates($content)), 'Any item but one with numbered units is offered one time.');
        $this->assertSame(1, substr_count(self::withoutTemplates($content), '<option value="yearly"'), 'Every item, a donation among them, may be offered monthly and yearly.');
        $this->assertSame(1, preg_match_all('/<button type="submit" class="[^"]*mh-repeater__remove" name="mhRepeater" value="remove prices 0" formnovalidate data-mh-repeater-remove>Remove<\/button>/', $content), 'Each row has Remove, a button.');
        $this->assertSame(1, substr_count($content, 'value="add prices" formnovalidate data-mh-repeater-add>+ Add price</button>'), 'Under the rows, + Add price adds one.');
        $this->assertStringNotContainsString('name="prices[0][remove]"', $content, 'Remove is no box.');
        $this->assertMatchesRegularExpression('/<fieldset class="mb-3"\s+data-mh-enabled-when="donation:0"\s+data-testid="numberedField"\s*>\s*<fieldset class="mh-choices" aria-describedby="item-numberedDonation">/', $content,
            'A donation has no numbered units: the choice is disabled, not hidden.');
        $this->assertStringContainsString('id="item-numberedDonation" data-mh-disabled-words hidden data-testid="numberedDonation">A donation has no numbered units.<', $content);
        $this->assertMatchesRegularExpression('/<fieldset\s+data-mh-enabled-when="donation:0"\s+data-testid="taxClassField">/', $content, 'A donation has no tax class of its own.');
        $this->assertMatchesRegularExpression('/data-mh-disabled-words\s+hidden\s+data-testid="taxClassDonation">Set for every donation on the Tax rates page\.</', $content);
        $this->assertSame(1, preg_match_all('/<fieldset class="mb-3"\s+data-mh-enabled-when="donation:1"\s+data-testid="anyAmount">/', self::withoutTemplates($content)), 'Any amount is for a donation, at each term.');
        $this->assertMatchesRegularExpression('/id="item-prices-0-anyAmountWhy" data-mh-disabled-words\s+hidden\s*>Only for a donation\.</', $content);
        $this->assertStringContainsString('aria-describedby="item-offered-hint"', $content);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items'), 'A new one reads no item.');
    }

    public function test_while_no_class_of_the_tax_table_is_taxed_the_form_asks_no_tax_class_and_sends_none(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/taxTable', 200, B::taxTable());

        $form = $this->get('/admin/store/new')->assertOk();

        $form->assertSeeInOrder(['Grace period, in days', 'Offered in the Store', 'Prices']);
        $form->assertDontSee('Tax class')->assertDontSee('Advised by')->assertDontSee('name="taxClassKey"', false)->assertDontSee('name="advisedBy"', false)
            ->assertDontSee('data-testid="taxClassField"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/taxTable'));
    }

    public function test_a_person_who_may_not_see_the_tax_table_is_drawn_the_tax_class_disabled_and_the_table_is_not_read(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $blind = $this->get('/admin/store/new')->assertOk();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/taxTable'));
        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClassKey"[^>]*data-testid="taxClass" disabled[^>]*>\s*<option value="" selected>Default<\/option>\s*<\/select>/', (string) $blind->getContent());
        $blind->assertSee(NoPermission::WORDS);
    }

    public function test_a_person_who_may_see_the_tax_table_and_not_set_it_is_drawn_its_classes_disabled(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit', 'money.taxTable.view']);
        $this->api->answer('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);
        $seen = (string) $this->get('/admin/store/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClassKey"[^>]*data-testid="taxClass" disabled[^>]*>.*Supplies<\/option>/s', $seen);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $seen);
    }

    public function test_an_item_bought_once_is_sent_with_its_one_time_price(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('POST', '/api/v1/items', 201, S::item('kit', 'Starter kit', ['numbered' => false, 'units' => null, 'freeUnits' => null]));

        $this->post('/admin/store', ['name' => 'Starter kit', 'description' => 'Gloves and glasses.', 'donation' => '0', 'numbered' => '0', 'takenBy' => 'membersInGoodStanding',
            'prices' => [['term' => 'once', 'amount' => '20'], ['term' => 'once', 'amount' => ''], ['term' => 'once', 'amount' => '']], 'gracePeriodDays' => '0', 'offered' => '1'])->assertRedirect('/admin/store/'.A::id('kit'));

        $this->assertSame(['name' => 'Starter kit', 'prices' => [['term' => 'once', 'price' => 2000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0,
            'description' => 'Gloves and glasses.', 'donation' => false, 'offered' => true, 'shownInStore' => false], $this->api->callsTo('POST', '/api/v1/items')[0]['body'], 'Shown in the Store left unticked sends that the Store does not show it.');
        $this->assertNull(session('admin.done'));
    }

    public function test_a_recurring_item_with_numbered_units_is_sent_and_its_tax_class_set_after(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('POST', '/api/v1/items', 201, S::item('tote', 'Storage bin'));
        $this->api->answer('PUT', '/api/v1/items/'.A::id('tote').'/taxClass', 200, S::item('tote', 'Storage bin'));

        $this->post('/admin/store', ['name' => 'Storage bin', 'description' => '', 'donation' => '0', 'numbered' => '1', 'takenBy' => 'membersInGoodStanding',
            'prices' => [['term' => 'monthly', 'amount' => '5'], ['term' => 'yearly', 'amount' => '50'], ['term' => 'once', 'amount' => '']], 'gracePeriodDays' => '14', 'taxClassKey' => 'goods', 'advisedBy' => 'The accountant', 'offered' => '1'])
            ->assertRedirect('/admin/store/'.A::id('tote'));

        $this->assertSame(['name' => 'Storage bin', 'prices' => [['term' => 'monthly', 'price' => 500], ['term' => 'yearly', 'price' => 5000]], 'numbered' => true,
            'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * 86400, 'description' => null, 'donation' => false, 'offered' => true, 'shownInStore' => false], $this->api->callsTo('POST', '/api/v1/items')[0]['body']);
        $this->assertSame(['taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $this->api->callsTo('PUT', '/api/v1/items/'.A::id('tote').'/taxClass')[0]['body']);
        $this->assertSame(S::item('tote', 'Storage bin')['etag'], $this->api->callsTo('PUT', '/api/v1/items/'.A::id('tote').'/taxClass')[0]['headers']['If-Match'] ?? null, 'The class is set with the tag the item\'s save answered, and nothing is read again for it.');
        $this->assertNull(session('admin.done'));
    }

    public function test_a_tax_class_left_as_it_is_is_not_sent(): void
    {
        $this->signInHolding(self::ALL);
        $toteId = A::id('tote');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['taxClassKey' => 'goods']));

        $this->patch('/admin/store/'.$toteId, ['name' => 'Storage bin', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14', 'taxClassKey' => 'goods', 'etag' => self::TAG])
            ->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/items/'.$toteId.'/taxClass'));
    }

    public function test_a_donation_of_any_amount_is_sent_with_no_amount(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('POST', '/api/v1/items', 201, self::donation());

        $this->post('/admin/store', ['name' => 'Tool fund', 'description' => 'Toward new tools.', 'donation' => '1', 'numbered' => '0', 'takenBy' => 'anyone',
            'prices' => [['term' => 'once', 'amount' => '', 'anyAmount' => '1'], ['term' => 'monthly', 'amount' => '', 'anyAmount' => '1'], ['term' => 'yearly', 'amount' => '']], 'gracePeriodDays' => '7', 'taxClassKey' => 'goods', 'offered' => '1'])
            ->assertRedirect('/admin/store/'.A::id('fund'));

        $this->assertSame(['name' => 'Tool fund', 'prices' => [['term' => 'once', 'price' => null], ['term' => 'monthly', 'price' => null]], 'numbered' => false, 'takenBy' => 'anyone',
            'gracePeriodSeconds' => 7 * 86400, 'description' => 'Toward new tools.', 'donation' => true, 'offered' => true, 'shownInStore' => false], $this->api->callsTo('POST', '/api/v1/items')[0]['body']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/items/'.A::id('fund').'/taxClass'), 'A donation has no tax class of its own.');
    }

    public function test_what_cannot_be_sent_is_shown_on_its_field_and_nothing_is_sent(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $fields = ['name' => 'Storage bin', 'donation' => '0', 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '14'];

        $this->assertBackWithRefusal($this->post('/admin/store', [...$fields, 'prices' => [['term' => 'monthly', 'amount' => ''], ['term' => 'yearly', 'amount' => '']]]), '/admin/store/new',
            'Some of what you entered is not right.', 'item-prices-0-term');
        $this->assertBackWithRefusal($this->post('/admin/store', [...$fields, 'prices' => [['term' => 'monthly', 'amount' => '5.001']]]), '/admin/store/new',
            'Some of what you entered is not right.', 'item-prices-0-amount');
        $this->assertBackWithRefusal($this->post('/admin/store', [...$fields, 'prices' => [['term' => 'monthly', 'amount' => '5'], ['term' => 'yearly', 'amount' => '5', 'anyAmount' => '1']]]), '/admin/store/new',
            'Some of what you entered is not right.', 'item-prices-1-amount');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items'));
    }

    public function test_a_refused_item_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('POST', '/api/v1/items', 400, A::refusal('malformed', 'An item with numbered units is offered by the month or by the year.', ['prices' => 'Monthly or yearly, for an item with numbered units.']));

        $this->post('/admin/store', ['name' => 'Tote', 'donation' => '0', 'numbered' => '1', 'prices' => [['term' => 'once', 'amount' => '5']], 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '0'])
            ->assertRedirect('/admin/store/new');
        $page = $this->get('/admin/store/new')->assertSee('An item with numbered units is offered by the month or by the year.')->assertSee('Monthly or yearly, for an item with numbered units.');
        $this->assertMatchesRegularExpression('/<select class="[^"]*is-invalid[^"]*" id="item-prices-0-term"/', (string) $page->getContent(), 'The refusal is shown at the rows.');
        $this->assertMatchesRegularExpression('/<option value="once"\s+selected/', (string) $page->getContent(), 'What was typed is put back.');
    }

    public function test_a_refused_tax_class_is_shown_on_the_form_of_the_item_added_in_the_apis_words(): void
    {
        $this->signInHolding(self::ALL);
        $toteId = A::id('tote');
        $this->api->answer('POST', '/api/v1/items', 201, S::item('tote', 'Storage bin'));
        $this->api->answer('PUT', '/api/v1/items/'.$toteId.'/taxClass', 400, A::refusal('malformed', 'Say who advised a taxed class.', ['advisedBy' => 'Who advised it.']));
        $this->api->fallback('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable(['taxed' => true]));

        $this->assertBackWithRefusal($this->post('/admin/store', ['name' => 'Storage bin', 'donation' => '0', 'numbered' => '1', 'takenBy' => 'membersInGoodStanding',
            'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14', 'taxClassKey' => 'goods']), '/admin/store/'.$toteId, 'Say who advised a taxed class.', 'item-advisedBy');
    }

    public function test_an_unreadable_currency_saves_nothing(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'Not now.'));
        $this->get('/admin/store/new')->assertOk();
        $this->app->forgetInstance(OrganizationTime::class);

        $this->assertBackWithRefusal($this->post('/admin/store', ['name' => 'Tote', 'donation' => '0', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '0']),
            '/admin/store/new', 'Nothing was saved: the organization\'s currency could not be read. Try again in a minute.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items'));
    }

    public function test_an_edit_sends_the_tag_it_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_item_as_it_stands(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $page = url('/admin/store/'.$toteId);
        $drawn = S::item('tote', 'Storage bin')['etag'];
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']));
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, ['etag' => '"r0000000000000000000000000000beef"'] + S::item('tote', 'Big tote', ['description' => 'A bigger tote.']));

        $this->get($page)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->call('PATCH', $page, ['name' => 'Storage bin', 'description' => 'A tote.', 'prices' => [['term' => 'monthly', 'amount' => '6']], 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '14', 'etag' => $drawn],
            [], [], ['HTTP_REFERER' => $page])->assertRedirect($page);

        $this->assertSame($drawn, $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['headers']['If-Match'] ?? null);
        $form = $this->get($page)->assertOk();
        $form->assertSeeInOrder(['Big tote', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('A tote.')->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
    }

    public function test_editing_an_item_starts_from_it_and_sends_every_price_left(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']));

        $form = $this->get('/admin/store/'.$toteId);

        self::assertAdminPage($form);
        self::assertStoreWords($form);
        $form->assertSee('Storage bin')->assertSee('A tote on the rack.')->assertSee('value="5.00"', false)->assertSee('value="50.00"', false)->assertSee('value="14"', false);
        $content = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#<div class="mb-3" data-testid="donationField">\s*<fieldset class="mh-choices" aria-describedby="item-setWhenMade-donation" disabled>.*?name="donation" value="0" checked.*?'
            .'data-testid="donationSetWhenMade">Can&\#039;t be changed once the item is made\.<#s', $content, 'Whether it is a donation is drawn disabled, as it was made.');
        $this->assertMatchesRegularExpression('#<fieldset class="mb-3"\s+data-testid="numberedField" disabled\s*>\s*<fieldset class="mh-choices" aria-describedby="item-setWhenMade-numbered">.*?name="numbered" value="1" checked.*?'
            .'data-testid="numberedSetWhenMade">Can&\#039;t be changed once the item is made\.<#s', $content, 'Whether it has numbered units is drawn disabled, as it was made.');
        $this->assertSame(2, preg_match_all('#<option value="once"\s+disabled>One time</option>#', self::withoutTemplates($content)), 'One time is drawn disabled at each row of an item with numbered units.');
        $this->assertSame(2, preg_match_all('#<fieldset class="mb-3"\s+disabled data-testid="anyAmount">#', self::withoutTemplates($content)), 'Any amount is drawn disabled for an item that is no donation.');
        $this->assertMatchesRegularExpression('/id="item-prices-0-anyAmountWhy" data-mh-disabled-words\s*>Only for a donation\.</', $content, 'Its words are shown.');
        $this->assertStringNotContainsString('data-mh-enabled-when', $content, 'An item edited is drawn as it is, whatever the script does.');
        $form->assertSeeInOrder(['value="monthly" selected', 'value="5.00"', 'value="yearly" selected', 'id="item-prices-1-amount"', 'value="50.00"', 'data-mh-repeater-template', 'id="item-prices-__place__-amount"'], false);
        $this->assertSame(2, substr_count(self::withoutTemplates((string) $form->getContent()), 'data-testid="priceRow"'), 'A row for each price, and no empty one.');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->patch('/admin/store/'.$toteId, ['name' => 'Storage bin', 'description' => 'A tote.', 'prices' => [['term' => 'monthly', 'amount' => '6'], ['term' => 'monthly', 'amount' => '']], 'takenBy' => 'adminsAssign', 'gracePeriodDays' => '7', 'etag' => self::TAG])
            ->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame(['name' => 'Storage bin', 'description' => 'A tote.', 'prices' => [['term' => 'monthly', 'price' => 600]], 'takenBy' => 'adminsAssign',
            'gracePeriodSeconds' => 7 * 86400, 'offered' => false, 'shownInStore' => false], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']);
        $this->assertSame('Item saved', session('admin.done'));
    }

    public function test_editing_an_item_with_no_numbered_units_offers_one_time_beside_monthly_and_yearly(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $kitId = A::id('kit');
        $this->api->answer('GET', '/api/v1/items/'.$kitId, 200, S::item('kit', 'Sticker sheet', ['numbered' => false, 'units' => null, 'freeUnits' => null,
            'prices' => [S::term('kitO', 'once', 2500), S::term('kitM', 'monthly', 300)]]));

        $form = $this->get('/admin/store/'.$kitId);

        $form->assertSeeInOrder(['value="once" selected', 'value="25.00"', 'value="monthly" selected', 'value="3.00"'], false);
        $this->assertDoesNotMatchRegularExpression('/<option value="once"[^>]*disabled/', (string) $form->getContent(), 'An item with no numbered units is offered one time.');
        $form->assertDontSee('data-mh-enabled-when="numbered', false)->assertSee('name="numbered" value="0" checked', false);
        $this->api->answer('PATCH', '/api/v1/items/'.$kitId, 200, S::item('kit', 'Sticker sheet', ['numbered' => false]));
        $this->patch('/admin/store/'.$kitId, ['name' => 'Sticker sheet', 'prices' => [['term' => 'once', 'amount' => '25.00'], ['term' => 'once', 'amount' => '20'], ['term' => 'once', 'amount' => '']], 'etag' => self::TAG,
            'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '0', 'offered' => '1'])->assertRedirect('/admin/store/'.$kitId);

        $this->assertSame(['name' => 'Sticker sheet', 'description' => null, 'prices' => [['term' => 'once', 'price' => 2500], ['term' => 'once', 'price' => 2000]], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 0, 'offered' => true, 'shownInStore' => false], $this->api->callsTo('PATCH', '/api/v1/items/'.$kitId)[0]['body']);
    }

    public function test_editing_a_donation_offers_any_amount_at_each_term_and_draws_the_tax_class_disabled(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::donation());
        $this->api->answer('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);

        $form = $this->get('/admin/store/'.A::id('fund'));

        $form->assertSeeInOrder(['value="once" selected', 'Any amount', 'value="monthly" selected', 'value="5.00"', 'Any amount', '<option value="yearly"', 'Any amount'], false);
        $form->assertSee('name="prices[0][anyAmount]" value="1" checked', false)->assertDontSee('name="prices[1][anyAmount]" value="1" checked', false);
        $form->assertDontSee('Only for a donation.')->assertDontSee('data-mh-enabled-when', false)->assertSee('name="donation" value="1" checked', false);
        $content = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled data-testid="taxClassField">.*?Tax class.*?Who advised this tax class.*?<div class="form-hint mb-3" data-mh-disabled-words\s+data-testid="taxClassDonation">Set for every donation on the Tax rates page\.</div>\s*</fieldset>#s',
            $content, 'A donation\'s tax class is drawn disabled, with the words that say why.');
        $this->api->answer('PATCH', '/api/v1/items/'.A::id('fund'), 200, self::donation());
        $this->patch('/admin/store/'.A::id('fund'), ['name' => 'Tool fund', 'prices' => [['term' => 'once', 'amount' => '', 'anyAmount' => '1'], ['term' => 'monthly', 'amount' => '5.00']],
            'takenBy' => 'anyone', 'gracePeriodDays' => '0', 'offered' => '1', 'etag' => self::TAG])->assertRedirect('/admin/store/'.A::id('fund'));
        $this->assertSame(['name' => 'Tool fund', 'description' => null, 'prices' => [['term' => 'once', 'price' => null], ['term' => 'monthly', 'price' => 500]], 'takenBy' => 'anyone',
            'gracePeriodSeconds' => 0, 'offered' => true, 'shownInStore' => false], $this->api->callsTo('PATCH', '/api/v1/items/'.A::id('fund'))[0]['body'], 'A save that changes nothing sends the item as it was.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/items/'.A::id('fund').'/taxClass'), 'A donation\'s tax class is never set.');
    }

    public function test_a_donation_is_sent_with_several_amounts_on_one_term_and_a_refusal_of_its_prices_is_shown_at_the_rows(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $fundId = A::id('fund');
        $this->api->answer('PATCH', '/api/v1/items/'.$fundId, 200, self::donation());
        $this->api->answer('PATCH', '/api/v1/items/'.$fundId, 400, A::refusal('malformed', 'Each amount is given once on a term.', ['prices' => 'Each price is given once.']));
        $rows = [['term' => 'once', 'amount' => '1'], ['term' => 'once', 'amount' => '1.50'], ['term' => 'once', 'amount' => '', 'anyAmount' => '1'], ['term' => 'monthly', 'amount' => '5']];

        $this->patch('/admin/store/'.$fundId, ['name' => 'Tool fund', 'prices' => $rows, 'takenBy' => 'anyone', 'gracePeriodDays' => '0', 'offered' => '1', 'etag' => self::TAG])->assertRedirect('/admin/store/'.$fundId);

        $this->assertSame([['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 150], ['term' => 'once', 'price' => null], ['term' => 'monthly', 'price' => 500]],
            ((array) $this->api->callsTo('PATCH', '/api/v1/items/'.$fundId)[0]['body'])['prices'] ?? null);
        $this->api->fallback('GET', '/api/v1/items/'.$fundId, 200, self::donation());
        $this->patch('/admin/store/'.$fundId, ['name' => 'Tool fund', 'prices' => [...$rows, ['term' => 'once', 'amount' => '1']], 'takenBy' => 'anyone', 'gracePeriodDays' => '0', 'etag' => self::TAG])
            ->assertRedirect('/admin/store/'.$fundId);
        $page = $this->get('/admin/store/'.$fundId)->assertSee('Each amount is given once on a term.')->assertSee('Each price is given once.')
            ->assertSee('name="prices[2][anyAmount]" value="1" checked', false)->assertSee('value="1.50"', false);
        $this->assertMatchesRegularExpression('/<select class="[^"]*is-invalid[^"]*" id="item-prices-4-term"/', (string) $page->getContent(), 'The refusal is shown at the rows.');
    }

    public function test_an_items_page_shows_its_units_its_recurring_items_and_its_waitlist(): void
    {
        $this->signInHolding(self::ALL);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([
            S::unit('unit', 'tote', ['state' => 'toClear', 'clearBy' => S::day('+25 days')]),
            S::unit('free', 'tote', ['number' => '15']),
            S::unit('gone', 'tote', ['number' => '9', 'state' => 'outOfUse', 'retiredAt' => A::MOMENT]),
        ]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([S::holding('old', 'past', 'Earlier Holder', ['state' => 'ended', 'unitReleasedAt' => A::MOMENT])], 'next'));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([S::holding('holding', 'member', 'Sample Member', ['term' => 'yearly', 'amount' => S::money(5000)])]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([
            S::holding('old', 'past', 'Earlier Holder', ['state' => 'ended', 'unitReleasedAt' => A::MOMENT]),
            S::holding('holding', 'member', 'Sample Member', ['term' => 'yearly', 'amount' => S::money(5000)]),
        ]));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/waitlistEntries', 200, A::list([
            self::entry('first', 'First Waiting', 'waiting', 1),
            self::entry('gone', 'Long Gone', 'left', null),
            self::entry('second', 'Second Offered', 'offered', 2),
        ]));

        $page = $this->get('/admin/store/'.$toteId);

        self::assertAdminPage($page);
        self::assertStoreWords($page);
        $page->assertSeeInOrder(['Storage bin', 'Item · $5.00 a month, $50.00 a year · Offered', 'A tote on the rack.', 'Add a unit'], false);
        $page->assertSeeInOrder(['Units', 'data-testid="unitNumber">14<', 'Rack B', 'data-testid="unitStatus">To clear<', 'data-testid="unitClearBy"', '>'.MembershipWords::day(S::day('+25 days')).'<', 'data-testid="unitHolder">Sample Member<',
            'data-testid="unitNumber">15<', 'data-testid="unitStatus">Free<', 'data-testid="unitNumber">9<', 'data-testid="unitStatus">Out of use<'], false);
        $page->assertSeeInOrder(['Recurring', 'Holder', 'Unit', 'Amount', 'Term', 'Status', 'Paid through',
            'Earlier Holder', 'Ended', 'Sample Member', '14, Rack B', '$50.00', 'Yearly', 'Active', MembershipWords::day(S::day('+16 days'))]);
        $page->assertSee('href="http://localhost/admin/store/recurring/'.A::id('holding').'?from='.rawurlencode('/admin/store/'.$toteId).'" data-testid="openRecurring"', false);
        $page->assertSeeInOrder(['Waitlist', 'Position', 'Person', 'Status', 'Joined', 'First Waiting', 'Waiting', 'Second Offered', 'Offered']);
        $page->assertDontSee('Long Gone');
        $page->assertSee('href="http://localhost/admin/store/units/'.A::id('unit').'?from='.rawurlencode('/admin/store/'.$toteId).'" data-testid="unitNumber"', false);
        $page->assertDontSee('data-testid="editUnit"', false)->assertDontSee('data-testid="editItem"', false);
        $calls = $this->api->callsTo('GET', '/api/v1/recurringItems');
        $this->assertCount(3, $calls, 'The holders of the units are read to the end of their pages, then the list\'s first page.');
        $this->assertSame(['itemId' => $toteId, 'limit' => '200'], $calls[0]['query']);
        $this->assertSame('next', $calls[1]['query']['cursor'] ?? null);
        $this->assertSame(['itemId' => $toteId, 'returnTotalSize' => 'true'], $calls[2]['query'], 'The list is read under its filters, a page at a time.');
    }

    public function test_an_items_page_draws_only_the_cards_the_person_may_see(): void
    {
        $this->signInHolding(['members.itemUnit.view']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([S::unit('unit', 'tote', ['state' => 'toClear'])]));

        $page = $this->get('/admin/store/'.$toteId);

        $page->assertSee('data-testid="unitStatus">To clear<', false)->assertDontSee('data-testid="unitHolder"', false);
        $page->assertDontSee('data-testid="recurring"', false)->assertDontSee('data-testid="waitlist"', false);
        foreach (['addUnit', 'save'] as $control) {
            AdminTestCase::assertControlDisabled($page, $control);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recurringItems'));
    }

    public function test_a_donations_page_has_its_recurring_items_and_no_units_or_waitlist(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->answer('GET', '/api/v1/items/'.A::id('fund'), 200, self::donation());
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([S::holding('gift', 'giver', 'Monthly Giver', ['item' => ['id' => A::id('fund'), 'etag' => '"ra75fb9d6fff3d922f64eb298667c7d78"', 'name' => 'Tool fund', 'donation' => true], 'unit' => null])]));

        $fund = $this->get('/admin/store/'.A::id('fund'));

        $fund->assertSeeInOrder(['Donation · Any amount one time, $5.00 a month · Offered', 'Recurring', 'Monthly Giver', '—', '$5.00', 'Monthly']);
        $fund->assertDontSee('data-testid="units"', false)->assertDontSee('data-testid="waitlist"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items/'.A::id('fund').'/units'));
    }

    public function test_a_refused_card_is_shown_in_the_apis_words_and_the_page_still_draws(): void
    {
        $this->signInHolding(self::ALL);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/recurringItems', 503, A::refusal('unavailable', 'The recurring items cannot be read now.'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/waitlistEntries', 503, A::refusal('unavailable', 'The waitlist cannot be read now.'));

        $this->get('/admin/store/'.$toteId)->assertOk()->assertSeeInOrder(['Units', 'No units yet.', 'Recurring', 'The recurring items cannot be read now.', 'Waitlist', 'This could not be read just now.']);
    }

    public function test_adding_a_unit_sends_its_number_and_where_it_is_and_goes_back_to_the_item(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));

        $form = $this->get('/admin/store/'.$toteId.'/units/new');

        self::assertAdminPage($form);
        self::assertStoreWords($form);
        $form->assertSeeInOrder(['Add a unit to Storage bin', 'Number', 'Location', 'Add the unit']);
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/units', 201, S::unit('unit', 'tote'));
        $this->post('/admin/store/'.$toteId.'/units', ['number' => '14', 'location' => 'Rack B'])->assertRedirect('/admin/store/'.$toteId);
        $this->assertSame(['number' => '14', 'location' => 'Rack B'], $this->api->callsTo('POST', '/api/v1/items/'.$toteId.'/units')[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_forms_page_whose_read_is_refused_answers_its_status_with_the_refusals_words_in_its_main_part(): void
    {
        // public/assets/modal.js opens the modal on such an answer and shows its main part with Close, in
        // place of loading the page whole: the words it shows are these.
        $this->signInHolding(['members.itemUnit.create']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 429, A::refusal('overLimit', 'Too many attempts. Try again in a minute.'));

        $form = $this->get('/admin/store/'.$toteId.'/units/new', [AnswerModal::HEADER => '1', 'Accept' => 'text/html'])->assertStatus(429);

        preg_match('#<main\b.*?</main>#s', (string) $form->getContent(), $main);
        $this->assertStringContainsString('Too many attempts. Try again in a minute.', $main[0] ?? '', 'The refusal\'s words stand in the page\'s main part.');
        $form->assertDontSee('data-mh-modal-body', false);
    }

    public function test_a_number_another_unit_has_goes_back_to_the_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/units', 409, A::refusal('unitNumberTaken', 'Another unit of this item is numbered 14 already.', ['number' => 'In use.']));
        $this->assertBackWithRefusal($this->post('/admin/store/'.$toteId.'/units', ['number' => '14', 'location' => 'Rack B']), '/admin/store/'.$toteId.'/units/new',
            'Another unit of this item is numbered 14 already.', 'unit-number');
    }

    public function test_a_units_page_is_its_form_and_save_sends_its_number_and_location_with_its_tag(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);

        $html = (string) $this->get('/admin/store/units/'.$unitId)->assertOk()->assertSee('<h1 class="page-title">Unit 14</h1>', false)->assertSee('value="Rack B"', false)->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/store/'.A::id('tote').'" title="Back to Storage bin" data-testid="back"', InPlace::part($html, ShowUnit::HEAD), 'Opened from nowhere, Back leads to its item, by name.');
        $this->api->answer('PATCH', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['location' => 'Rack C']), 'holding' => null]);
        $this->patch('/admin/store/units/'.$unitId, ['number' => '14', 'location' => 'Rack C', 'drawnNumber' => '14', 'drawnLocation' => 'Rack B', 'etag' => self::TAG])->assertRedirect('/admin/store/units/'.$unitId);

        $sent = $this->api->callsTo('PATCH', '/api/v1/itemUnits/'.$unitId)[0];
        $this->assertSame(['number' => '14', 'location' => 'Rack C'], $sent['body']);
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null);
        $this->assertSame('Unit saved', session('admin.done'));
        $this->patch('/admin/store/units/'.$unitId, ['number' => '14', 'location' => 'Rack B', 'drawnNumber' => '14', 'drawnLocation' => 'Rack B', 'etag' => self::TAG])
            ->assertRedirect('/admin/store/units/'.$unitId)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/itemUnits/'.$unitId), 'A form sent as it was drawn sends nothing.');
    }

    public function test_a_units_page_says_whose_it_is_its_paid_through_and_clear_by_days_its_notices_and_confirm_empty_sends_the_line_typed(): void
    {
        $this->signInHolding(['members.itemUnit.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit', 'members.recurringItem.view']);
        $unitId = A::id('unit');
        $expired = S::holding('holding', 'member', 'Sample Member', ['state' => 'expired', 'nextDueOn' => null, 'paidThrough' => S::day('-20 days')]);
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r6bf6de548ef2c04eb7badeb68a57611f"', 'unit' => S::unit('unit', 'tote', ['state' => 'toClear', 'clearBy' => S::day('+25 days'), 'holder' => A::personSummary('member', 'Sample Member')]), 'holding' => $expired]);
        $this->api->answer('GET', '/api/v1/recurringItems/'.A::id('holding').'/messages', 200, ['items' => [
            ['id' => A::id('message'), 'etag' => '"r6bf6de548ef2c04eb7badeb68a57611f"', 'person' => ['id' => 'PersonPersonPersonPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'eventRegistrationId' => null, 'notificationKey' => 'item.unitToClear', 'channel' => 'email', 'sentAt' => A::MOMENT, 'state' => 'delivered', 'test' => false, 'broadcast' => null],
        ], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/store/units/'.$unitId);

        self::assertAdminPage($page);
        self::assertStoreWords($page);
        $page->assertSeeInOrder(['Unit 14', 'To clear', 'Rack B', 'data-testid="unitState">To clear<', 'data-testid="unitHolder"', 'Sample Member', 'Item', 'Storage bin</a>, Expired',
            'data-testid="unitPaid">'.MembershipWords::day(S::day('-20 days')).'<', 'data-testid="unitClearBy">'.MembershipWords::day(S::day('+25 days')).'<', 'data-testid="unitNotices"', 'Clear the unit', 'Delivered'], false);
        $page->assertSee('data-testid="confirmEmpty"', false)->assertSee('name="note"', false)->assertDontSee('data-testid="retireUnit"', false);
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found));
        $key = $found[1] ?? '';

        $this->api->answer('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty', 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->post('/admin/store/units/'.$unitId.'/releases', ['idempotencyKey' => $key, 'etag' => self::TAG, 'note' => 'Two jars of screws, kept on the shelf.'])->assertRedirect('/admin/store/units/'.$unitId);
        $this->post('/admin/store/units/'.$unitId.'/releases', ['idempotencyKey' => str_repeat('cd', 16), 'etag' => self::TAG, 'note' => ''])->assertRedirect('/admin/store/units/'.$unitId);

        $sent = $this->api->callsTo('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty');
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $this->assertSame(['note' => 'Two jars of screws, kept on the shelf.'], $sent[0]['body']);
        $this->assertSame([], $sent[1]['body'] ?? [], 'No line typed, none is sent.');
        $this->assertNull(session('admin.done'));
    }

    public function test_confirm_empty_is_drawn_disabled_for_a_person_who_may_not_confirm_a_unit_empty(): void
    {
        $this->signInHolding(['members.itemUnit.view']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r6bf6de548ef2c04eb7badeb68a57611f"', 'unit' => S::unit('unit', 'tote', ['state' => 'toClear', 'clearBy' => S::day('+25 days')]), 'holding' => null]);

        $html = (string) $this->get('/admin/store/units/'.$unitId)->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<[^>]*data-testid="confirmEmpty"[^>]*>/', $html, $found));
        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'"', $found[0] ?? '', 'Drawn, and disabled with the kit\'s words.');
    }

    public function test_a_unit_still_held_by_a_running_recurring_item_is_not_offered_to_empty_and_its_refusal_is_shown(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $read = ['etag' => '"r6bf6de548ef2c04eb7badeb68a57611f"', 'unit' => S::unit('unit', 'tote', ['state' => 'paid']), 'holding' => S::holding('holding', 'member', 'Sample Member')];
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, $read);

        $this->get('/admin/store/units/'.$unitId)->assertSee('data-testid="unitPaid">'.MembershipWords::day(S::day('+16 days')).'<', false)->assertDontSee('data-testid="confirmEmpty"', false);

        $this->api->answer('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty', 409, A::refusal('recurringItemStillRuns', 'This unit is still assigned, so it is found empty only once that has ended or expired.'));
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, $read);
        $this->assertBackWithRefusal($this->post('/admin/store/units/'.$unitId.'/releases', ['idempotencyKey' => str_repeat('ab', 16), 'etag' => self::TAG]), '/admin/store/units/'.$unitId,
            'This unit is still assigned, so it is found empty only once that has ended or expired.');
    }

    public function test_retiring_a_free_unit_goes_back_to_its_item(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);

        $this->get('/admin/store/units/'.$unitId)->assertSee('data-testid="retireUnit"', false)->assertSee('data-testid="unitState">Free<', false);
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['retiredAt' => A::MOMENT]), 'holding' => null]);
        $this->delete('/admin/store/units/'.$unitId, ['etag' => self::TAG])->assertRedirect('/admin/store/'.A::id('tote').'?from='.rawurlencode('/admin/store'));
        $this->assertNull(session('admin.done'));
    }

    public function test_retiring_a_held_unit_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 409, A::refusal('unitHeld', 'This unit is assigned, so it is deleted only once it is found empty.'));
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->assertBackWithRefusal($this->delete('/admin/store/units/'.$unitId, ['etag' => self::TAG]), '/admin/store/units/'.$unitId, 'This unit is assigned, so it is deleted only once it is found empty.');
    }

    public function test_a_recurring_item_names_whose_it_is_and_ending_it_says_until_when(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('holding');
        $one = S::holding('holding', 'member', 'Sample Member', ['payer' => A::personSummary('payer', 'Paying Member'), 'assignedWithoutCharge' => true, 'assignmentReason' => 'A thank you for the open house.', 'yours' => ['mayEnd' => true, 'renewal' => null]]);
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, $one);

        $page = $this->get('/admin/store/recurring/'.$id);

        self::assertAdminPage($page);
        self::assertStoreWords($page);
        $page->assertSeeInOrder(['Storage bin: Sample Member', 'Active', 'End', 'Recurring item', 'Holder', 'Sample Member', 'Paid for by', 'Paying Member', 'Amount', '$5.00', 'Term', 'Monthly', 'Unit', '14, Rack B', 'Status', 'Active',
            'Given without charge', 'A thank you for the open house.']);
        $this->assertStringNotContainsString('data-testid="save"', InPlace::part((string) $page->getContent(), 'recurringHead'), 'It has no field, so no Save: End stands where Save would.');
        $page->assertSee('href="http://localhost/admin/store/'.A::id('tote').'"', false)->assertDontSee('data-testid="confirmEmpty"', false);
        $page->assertSee('action="http://localhost/admin/store/recurring/'.$id.'/ending"', false)->assertDontSee('data-testid="endRecurring">End<span', false);
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, ['etag' => '"rc60c79964055e4a080178510c64aa198"', ...$one, 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null]);

        $this->put('/admin/store/recurring/'.$id.'/ending', ['etag' => self::TAG])->assertRedirect('/admin/store/recurring/'.$id);

        $this->assertNull(session('admin.done'));
    }

    public function test_a_monthly_donation_is_stopped(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('gift');
        $gift = S::holding('gift', 'giver', 'Monthly Giver', ['item' => ['id' => A::id('fund'), 'etag' => '"ra75fb9d6fff3d922f64eb298667c7d78"', 'name' => 'Tool fund', 'donation' => true], 'unit' => null, 'yours' => ['mayEnd' => true, 'renewal' => null]]);
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, $gift);

        $page = $this->get('/admin/store/recurring/'.$id);

        $page->assertSeeInOrder(['Tool fund', 'Monthly Giver', 'Stop', 'Stop Tool fund for Monthly Giver?', 'It ends now and is not charged again.']);
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, ['etag' => '"r37410ee651d468a505b4b7fb46df4ae8"', ...$gift, 'state' => 'ended', 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null]);
        $this->put('/admin/store/recurring/'.$id.'/ending', ['etag' => self::TAG])->assertRedirect('/admin/store/recurring/'.$id);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_recurring_item_the_person_may_not_end_draws_end_disabled_with_the_kits_sentence(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('holding');
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member', ['yours' => ['mayEnd' => false, 'renewal' => null]]));

        $page = $this->get('/admin/store/recurring/'.$id);

        AdminTestCase::assertControlDisabled($page, 'endRecurring');
        $page->assertSee('title="'.NoPermission::WORDS.'" data-testid="endRecurring">End<span class="visually-hidden">, '.NoPermission::WORDS.'</span></button>', false);
        $page->assertDontSee('action="http://localhost/admin/store/recurring/'.$id.'/ending"', false);
    }

    public function test_an_ended_recurring_item_whose_unit_was_not_emptied_offers_emptying_with_the_units_own_tag_and_comes_back_to_it(): void
    {
        $this->signInHolding(['members.recurringItem.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $id = A::id('holding');
        $holding = S::holding('holding', 'member', 'Sample Member', ['state' => 'ended', 'nextDueOn' => null, 'endingAskedAt' => A::MOMENT, 'yours' => ['mayEnd' => true, 'renewal' => null]]);
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, $holding);
        $this->api->answer('GET', '/api/v1/itemUnits/'.A::id('unit'), 200, ['etag' => self::UNIT_TAG, 'unit' => S::unit('unit', 'tote', ['state' => 'toClear']), 'holding' => $holding]);

        $page = $this->get('/admin/store/recurring/'.$id);

        $page->assertSee('data-testid="confirmEmpty"', false)->assertDontSee('data-testid="endRecurring"', false)->assertSee('Not charged again');
        $page->assertSee('name="fromHolding" value="'.$id.'"', false);
        $page->assertSee('<input type="hidden" name="etag" value="'.e(self::UNIT_TAG).'">', false);
        $this->api->answer('POST', '/api/v1/itemUnits/'.A::id('unit').'/confirmEmpty', 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->post('/admin/store/units/'.A::id('unit').'/releases', ['idempotencyKey' => str_repeat('cd', 16), 'fromHolding' => $id, 'etag' => self::UNIT_TAG])
            ->assertRedirect('/admin/store/recurring/'.$id);
        $this->assertSame(self::UNIT_TAG, $this->api->callsTo('POST', '/api/v1/itemUnits/'.A::id('unit').'/confirmEmpty')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_recurring_item_of_someone_the_admin_may_not_see_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('holding');
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 404, A::refusal('notFound', 'There is no such recurring item.'));

        $this->get('/admin/store/recurring/'.$id)->assertSee('There is no such recurring item.');
    }

    public function test_assigning_a_person_an_item_offers_each_recurring_price_and_says_where_no_unit_is_free(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/items', 200, A::list([
            S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500), S::term('toteY', 'yearly', 5000), S::term('toteO', 'once', 900)]]),
            S::item('pallet', 'Pallet bay', ['freeUnits' => 0, 'prices' => [S::term('palletY', 'yearly', 12000)]]),
            S::item('locker', 'Retired locker', ['offered' => false]),
        ]));

        $form = $this->get('/admin/people/'.$personId.'/recurringItems/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Assign item', 'For Sample Member', 'Item', 'Storage bin', '$5.00 a month', '$50.00 a year', 'Pallet bay', 'Every unit of this item is taken.',
            'Give the first payment without charge', 'Reason for assigning it without charge', 'Assign it']);
        $form->assertDontSee('Retired locker')->assertDontSee('value="'.A::id('palletY').'"', false)->assertDontSee('value="'.A::id('toteO').'"', false);
        $form->assertSee('value="'.A::id('toteY').'"', false);
        $this->assertSame('false', $this->api->callsTo('GET', '/api/v1/items')[0]['query']['donation'] ?? null, 'A donation is not assigned.');
    }

    public function test_assigning_an_item_asks_the_reauthentication_and_sends_the_price_once_with_the_reason_where_it_is_free(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';
        $action = '/admin/people/'.$personId.'/recurringItems';
        $key = str_repeat('ef', 16);
        $reason = 'Keeps the class materials for the shop.';
        $words = 'Assign Storage bin to Sample Member without charge.';
        $taken = ['recurringItem' => S::holding('holding', 'member', 'Sample Member', ['assignedWithoutCharge' => true, 'assignmentReason' => $reason]), 'charge' => null];
        $this->api->answer('POST', '/api/v1/recurringItems', 403, A::refusal('reauthenticationNeeded', 'Confirm it is you first.'));
        $this->api->answer('POST', '/api/v1/recurringItems', 202, $taken);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['action' => $words] + A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin')]));

        $first = $this->from($form)->post($action, ['itemPriceId' => A::id('toteM'), 'withoutCharge' => '1', 'reason' => $reason, 'shownTotal' => '0 USD', 'idempotencyKey' => $key]);

        $first->assertRedirect($form);
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun, 'Assigning an item asks the reauthentication.');
        $this->assertSame(['operationId' => 'assignItem', 'pathParameters' => []], $begun[0]['body']);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recurringItems'), 'Nothing is assigned before the reauthentication.');
        $this->get($form)->assertSee('data-testid="confirmDialog"', false)->assertSee($words);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->assertSame($action, $dialog['sendTo']);
        $this->assertStringNotContainsString($reason, (string) json_encode($dialog), 'What was typed is never in the dialog.');

        $again = $this->from($form)->post($action, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/people/'.$personId);
        $calls = $this->api->callsTo('POST', '/api/v1/recurringItems');
        $this->assertCount(2, $calls, 'The price is sent once after the reauthentication.');
        $this->assertSame(['personId' => $personId, 'itemPriceId' => A::id('toteM'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'withoutCharge' => true, 'reason' => $reason], $calls[1]['body']);
        $this->assertSame($key, $calls[1]['headers']['Idempotency-Key'], 'The sending after the reauthentication carries the same key.');
        $this->assertSame('Item assigned', session('admin.done'));
    }

    public function test_a_charged_item_assigned_sends_no_reason(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $this->api->answer('POST', '/api/v1/recurringItems', 202, ['recurringItem' => S::holding('holding', 'member', 'Sample Member'), 'charge' => S::charge('ordered', 'member')]);

        $this->post('/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'reason' => 'Left over', 'shownTotal' => '500 USD', 'idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/admin/people/'.$personId);
        $this->assertSame(['personId' => $personId, 'itemPriceId' => A::id('toteM'), 'expectedTotal' => ['amount' => 500, 'currency' => 'USD'], 'withoutCharge' => false], $this->api->callsTo('POST', '/api/v1/recurringItems')[0]['body']);
        $this->assertSame('Item assigned and charged', session('admin.done'));
    }

    public function test_a_refused_assignment_goes_back_to_the_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $this->api->answer('POST', '/api/v1/recurringItems', 409, A::refusal('noUnitFree', 'Every unit of this item is taken.'));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin')]));
        $this->assertBackWithRefusal($this->post('/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'shownTotal' => '500 USD', 'idempotencyKey' => str_repeat('cd', 16)]),
            '/admin/people/'.$personId.'/recurringItems/new', 'Every unit of this item is taken.');
    }

    public function test_assign_draws_the_confirm_from_the_preview_and_confirm_sends_the_amount_it_showed(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';
        $action = '/admin/people/'.$personId.'/recurringItems';
        $key = str_repeat('ab', 16);
        $this->api->fallback('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500)]])]));
        $this->api->answer('POST', '/api/v1/recurringItems/preview', 200, ['priceBeforeTax' => S::money(400), 'tax' => S::money(32), 'total' => S::money(432), 'creditApplied' => S::money(100), 'amountDue' => S::money(332)] + S::preview(432));
        $this->api->answer('POST', '/api/v1/recurringItems', 202, ['recurringItem' => S::holding('holding', 'member', 'Sample Member'), 'charge' => S::charge('ordered', 'member')]);

        $this->from($form)->post($action, ['itemPriceId' => A::id('toteM'), 'idempotencyKey' => $key])->assertRedirect($form);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/recurringItems'), 'Assign assigns nothing.');
        $confirm = $this->get($form)->assertOk();

        $this->assertSame(['personId' => $personId, 'itemPriceId' => A::id('toteM'), 'withoutCharge' => false], $this->api->callsTo('POST', '/api/v1/recurringItems/preview')[0]['body']);
        $confirm->assertSeeInOrder(['Assign item', 'For Sample Member', 'Storage bin, $5.00 a month', 'For', 'Price', '$4.00', 'Tax', '$0.32', 'Credit', '$1.00',
            'Charged to the saved card of whoever pays for them', '$3.32', 'Confirm']);
        $confirm->assertSee('name="shownTotal" value="332 USD"', false)->assertSee('data-testid="assignItemConfirm"', false)->assertDontSee('data-testid="assignItemForm"', false);

        $this->from($form)->post($action, ['itemPriceId' => A::id('toteM'), 'shownTotal' => '332 USD', 'idempotencyKey' => $key])->assertRedirect('/admin/people/'.$personId);
        $this->assertSame(['personId' => $personId, 'itemPriceId' => A::id('toteM'), 'expectedTotal' => ['amount' => 332, 'currency' => 'USD'], 'withoutCharge' => false],
            $this->api->callsTo('POST', '/api/v1/recurringItems')[0]['body']);
    }

    public function test_assign_in_a_modal_draws_the_confirm_in_the_same_modal(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';

        $this->call('POST', '/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::fromModal(url('/admin/people/'.$personId)))
            ->assertRedirect($form);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/recurringItems'));
    }

    public function test_a_confirm_given_without_charge_says_so_and_with_no_unit_free_confirm_is_disabled(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';
        $this->api->fallback('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500)]])]));
        $this->api->answer('POST', '/api/v1/recurringItems/preview', 200, S::preview(0, 0));

        $this->from($form)->post('/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'withoutCharge' => '1', 'reason' => 'For the class.', 'idempotencyKey' => str_repeat('ab', 16)]);
        $confirm = $this->get($form)->assertOk();

        $this->assertSame(['personId' => $personId, 'itemPriceId' => A::id('toteM'), 'withoutCharge' => true], $this->api->callsTo('POST', '/api/v1/recurringItems/preview')[0]['body']);
        $confirm->assertSee('Given without charge')->assertSee('name="reason" value="For the class."', false)->assertSee('name="withoutCharge" value="1"', false);
        $confirm->assertSee('Every unit of this item is taken.')->assertSee('data-testid="modalSave"', false);
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*>\s*Confirm#s', (string) $confirm->getContent());
    }

    public function test_an_assignment_refused_because_the_price_changed_draws_the_confirm_again_with_the_new_amount(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';
        $this->api->fallback('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500)]])]));
        $this->api->answer('POST', '/api/v1/recurringItems', 409, A::refusal('priceChanged', 'This costs $6.00. Check the amount and try again.'));
        $this->api->answer('POST', '/api/v1/recurringItems/preview', 200, S::preview(600));

        $this->from($form)->post('/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'shownTotal' => '500 USD', 'idempotencyKey' => str_repeat('ab', 16)])->assertRedirect($form);
        $again = $this->get($form)->assertOk();

        $again->assertSeeInOrder(['This costs $6.00. Check the amount and try again.', 'Storage bin, $5.00 a month', '$6.00', 'Confirm']);
        $again->assertSee('name="shownTotal" value="600 USD"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recurringItems/preview'));
    }

    public function test_a_confirm_whose_outcome_is_not_known_is_sent_again_with_its_key_and_another_assignment_with_a_new_one(): void
    {
        $this->signInHolding(['members.recurringItem.create', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/recurringItems/new';
        $action = '/admin/people/'.$personId.'/recurringItems';
        $this->api->fallback('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin', ['prices' => [S::term('toteM', 'monthly', 500), S::term('toteY', 'yearly', 5000)]])]));
        $this->api->fallback('POST', '/api/v1/recurringItems/preview', 200, S::preview(500));
        $this->api->answer('POST', '/api/v1/recurringItems', 503, A::refusal('unavailable', 'This is not available right now. Try again in a minute.'));
        $this->api->answer('POST', '/api/v1/recurringItems', 202, ['recurringItem' => S::holding('holding', 'member', 'Sample Member'), 'charge' => S::charge('ordered', 'member')]);
        $this->api->answer('POST', '/api/v1/recurringItems', 503, A::refusal('unavailable', 'This is not available right now. Try again in a minute.'));

        $confirm = $this->confirmOf($form, $action, ['itemPriceId' => A::id('toteM'), 'idempotencyKey' => (string) $this->keyOn($this->get($form))]);
        $first = $this->keyOn($confirm);
        $this->from($form)->post($action, $this->confirmFields($confirm))->assertRedirect($form);
        $refused = $this->get($form)->assertOk()->assertSee('data-testid="assignItemForm"', false)->assertDontSee('data-testid="assignItemConfirm"', false);

        $again = $this->confirmOf($form, $action, ['itemPriceId' => A::id('toteM'), 'idempotencyKey' => (string) $this->keyOn($refused), 'keyFor' => $this->keyForOn($refused)]);
        $this->assertSame($first, $this->keyOn($again), 'The same assignment carries the key its first Confirm sent.');
        $this->from($form)->post($action, $this->confirmFields($again))->assertRedirect('/admin/people/'.$personId);
        $calls = $this->api->callsTo('POST', '/api/v1/recurringItems');
        $this->assertSame([$first, $first], [$calls[0]['headers']['Idempotency-Key'], $calls[1]['headers']['Idempotency-Key']]);

        $this->from($form)->post($action, $this->confirmFields($again))->assertRedirect($form);
        $refusedAgain = $this->get($form)->assertOk();
        $other = $this->confirmOf($form, $action, ['itemPriceId' => A::id('toteY'), 'idempotencyKey' => (string) $this->keyOn($refusedAgain), 'keyFor' => $this->keyForOn($refusedAgain)]);
        $this->assertNotSame($first, $this->keyOn($other), 'Another price is another assignment, with a key of its own.');
    }

    /**
     * Press Assign with the form's fields, and draw the confirm it leads to.
     *
     * @param  string  $form  The form's page.
     * @param  string  $action  The form's address.
     * @param  array<string, string>  $fields  What the form sends.
     * @return TestResponse<Response>
     */
    private function confirmOf(string $form, string $action, array $fields): TestResponse
    {
        $this->from($form)->post($action, $fields)->assertRedirect($form);

        return $this->get($form)->assertOk()->assertSee('data-testid="assignItemConfirm"', false);
    }

    /**
     * What a drawn confirm's Confirm sends: its hidden fields.
     *
     * @param  TestResponse<Response>  $confirm  The confirm.
     * @return array<string, string>
     */
    private function confirmFields(TestResponse $confirm): array
    {
        preg_match_all('#<input type="hidden" name="([A-Za-z]+)" value="([^"]*)">#', (string) $confirm->getContent(), $found, PREG_SET_ORDER);
        $fields = [];
        foreach ($found as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value);
        }

        return $fields;
    }

    /**
     * The idempotency key a drawn form carries.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private function keyOn(TestResponse $page): ?string
    {
        return $this->confirmFields($page)['idempotencyKey'] ?? null;
    }

    /**
     * The assignment a drawn form's key was last sent for.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private function keyForOn(TestResponse $page): string
    {
        return $this->confirmFields($page)['keyFor'] ?? '';
    }

    public function test_the_list_shows_each_items_first_picture_small_beside_its_name(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $this->api->answer('GET', '/api/v1/items', 200, A::list([
            S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]),
            self::donation(),
        ]));

        $html = (string) $this->get('/admin/store')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<img class="mh-item-name__picture" src="'.preg_quote('/items/'.A::id('tote').'/pictures/'.A::id('pic1'), '#').'" width="400" height="300" alt=""\s+data-testid="itemPicture">\s*<a href="[^"]+" data-testid="itemName">Storage bin</a>#', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="itemPicture"'), 'An item with no picture shows none, and one with two shows its first.');
        $this->assertStringNotContainsString(A::id('pic2'), $html);
    }

    public function test_an_items_page_shows_its_pictures_in_order_with_make_first_remove_and_add_picture_in_the_cards_head(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2'), self::picture('pic3')]]));

        $page = $this->get('/admin/store/'.$toteId);
        $html = (string) $page->getContent();
        $card = InPlace::part($html, 'itemPictures');

        self::assertStoreWords($page);
        $page->assertSeeInOrder(['Pictures', 'Add picture', A::id('pic1'), 'Remove picture 1?', A::id('pic2'), 'Make first', 'Remove picture 2?', A::id('pic3'), 'Make first', 'Remove picture 3?'], false);
        $this->assertMatchesRegularExpression('#<div class="card-header">.*<div class="card-actions">.*href="'.preg_quote(url('/admin/store/'.$toteId.'/pictures/new'), '#').'" data-mh-modal(="")? data-mh-choose-file="itemPictureFile" data-mh-target="itemPictures" data-testid="addPicture">Add picture</a>#s', $card);
        $this->assertStringContainsString('<template id="itemPictureFile" data-mh-action="'.url('/admin/store/'.$toteId.'/pictures').'?fromCard=1">', $card, 'Add picture opens the file chooser and sends the picture as it is chosen.');
        $this->assertStringNotContainsString('enctype="multipart/form-data"', $card, 'No form stands open on the card.');
        $this->assertSame(2, substr_count($html, 'data-testid="makeFirst"'), 'The first picture offers no Make first.');
        $this->assertSame(3, substr_count($html, 'data-testid="removePicture"'));
        $this->assertStringContainsString('action="'.url('/admin/store/'.$toteId.'/pictures/'.A::id('pic2').'/first').'"', $html);
        $this->assertStringContainsString('action="'.url('/admin/store/'.$toteId.'/pictures/'.A::id('pic3')).'"', $html);
        $this->assertStringContainsString('src="/items/'.$toteId.'/pictures/'.A::id('pic2').'" width="400" height="300" alt="Picture 2"', $html);
        $this->assertStringNotContainsString('src="'.url('/admin/store/'), $html);
    }

    public function test_the_form_that_adds_a_picture_is_a_page_of_its_own_with_its_field_its_limits_and_its_key(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');

        $page = $this->get('/admin/store/'.$toteId.'/pictures/new')->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeInOrder(['data-mh-modal-body', 'Add a picture', 'enctype="multipart/form-data"', 'Picture', 'type="file"', 'accept="image/jpeg,image/png,image/webp"',
            'data-mh-picture', 'JPEG, PNG or WebP, up to 10 MB. Shown to everyone who can see the item.', 'Cancel', 'Add picture'], false);
        $this->assertStringContainsString('action="'.url('/admin/store/'.$toteId.'/pictures').'"', $html);
        $this->assertStringContainsString('href="'.url('/admin/store/'.$toteId).'" data-mh-modal-close', $html);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $html);
        $this->assertStringContainsString('/assets/camera.js', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items/'.$toteId), 'The form reads nothing of the item.');
    }

    public function test_an_item_with_no_pictures_says_so_and_a_person_who_may_not_manage_items_is_drawn_the_pictures_presses_disabled(): void
    {
        $this->signInHolding(['members.itemUnit.view']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([]));

        $page = $this->get('/admin/store/'.$toteId)->assertSee(A::id('pic2'), false);
        foreach (['makeFirst', 'removePicture', 'addPicture'] as $control) {
            AdminTestCase::assertControlDisabled($page, $control);
        }
        $this->get('/admin/store/'.$toteId)->assertSeeInOrder(['Pictures', 'No pictures yet.']);
    }

    public function test_adding_a_picture_sends_its_bytes_once_with_the_key_and_goes_back_to_the_item(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $key = str_repeat('ab', 16);
        $bytes = "\x89PNG\r\n\x1a\nsample";
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 201, self::picture('pic1'));

        $this->post('/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => $key, 'picture' => UploadedFile::fake()->createWithContent('shelf.png', $bytes)])
            ->assertRedirect('/admin/store/'.$toteId);

        $sent = $this->api->callsTo('POST', '/api/v1/items/'.$toteId.'/pictures');
        $this->assertCount(1, $sent);
        $this->assertSame($bytes, $sent[0]['body']);
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_picture_refused_is_shown_in_the_servers_words_on_its_form(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $form = '/admin/store/'.$toteId.'/pictures/new';
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 422, A::refusal('fileRefused', 'That file is not a picture we can use.', ['picture' => 'That file is not a picture we can use.']));
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 422, A::refusal('itemPictureLimitReached', 'An item has six pictures at most. Remove one first.'));

        $this->assertBackWithRefusal($this->post('/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => str_repeat('ab', 16), 'picture' => UploadedFile::fake()->createWithContent('a.png', 'not a picture')]),
            $form, 'That file is not a picture we can use.', 'item-picture');
        $this->post('/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => str_repeat('cd', 16), 'picture' => UploadedFile::fake()->createWithContent('b.png', "\x89PNG\r\n\x1a\nseventh")])->assertRedirect($form);
        $this->get($form)->assertSee('An item has six pictures at most. Remove one first.');
    }

    public function test_a_form_with_no_file_is_refused_and_nothing_is_sent(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');

        $this->assertBackWithRefusal($this->post('/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => str_repeat('ab', 16)]), '/admin/store/'.$toteId.'/pictures/new', 'Choose a picture to add.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items/'.$toteId.'/pictures'));
    }

    public function test_make_first_sends_the_order_with_that_picture_first_and_the_others_kept(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $item = S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2'), self::picture('pic3')]]);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, $item);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, $item);

        $this->put('/admin/store/'.$toteId.'/pictures/'.A::id('pic3').'/first', ['etag' => self::TAG])->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame(['pictureIds' => [A::id('pic3'), A::id('pic1'), A::id('pic2')]], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_make_first_for_a_picture_the_item_does_not_have_is_not_found_and_a_refusal_is_shown(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $item = S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, $item);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, $item);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 400, A::refusal('malformed', 'The pictures have changed. Try again.'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, $item);

        $this->assertBackWithRefusal($this->put('/admin/store/'.$toteId.'/pictures/'.A::id('other').'/first', ['etag' => self::TAG]), '/admin/store/'.$toteId, 'That picture is not on this item.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId));
        $this->assertBackWithRefusal($this->put('/admin/store/'.$toteId.'/pictures/'.A::id('pic2').'/first', ['etag' => self::TAG]), '/admin/store/'.$toteId, 'The pictures have changed. Try again.');
    }

    public function test_removing_a_picture_goes_back_to_the_item_and_a_refusal_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $path = '/api/v1/items/'.$toteId.'/pictures/'.A::id('pic1');
        $this->api->answer('DELETE', $path, 204);
        $this->api->answer('DELETE', $path, 404, A::refusal('notFound', 'There is no such picture.'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));

        $this->delete('/admin/store/'.$toteId.'/pictures/'.A::id('pic1'))->assertRedirect('/admin/store/'.$toteId);
        $this->assertNull(session('admin.done'));
        $this->assertBackWithRefusal($this->delete('/admin/store/'.$toteId.'/pictures/'.A::id('pic1')), '/admin/store/'.$toteId, 'There is no such picture.');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path));
    }

    public function test_an_items_save_redraws_its_head_and_its_form_in_place(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $page = url('/admin/store/'.$toteId);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Big tote', ['description' => 'Now bigger.']));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Big tote', ['description' => 'Now bigger.']));

        $this->call('PATCH', '/admin/store/'.$toteId, ['name' => 'Big tote', 'description' => 'Now bigger.', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'takenBy' => 'adminsAssign', 'gracePeriodDays' => '7', 'etag' => self::TAG], [], [], InPlace::pressed(ShowItem::WHOLE, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowItem::WHOLE))->getContent();

        $parts = InPlace::parts($html, ShowItem::WHOLE);
        $this->assertStringContainsString('Big tote', $parts['itemHead']);
        $this->assertStringContainsString('Now bigger.', $parts['itemBody']);
        $this->assertStringContainsString('data-mh-target="'.ShowItem::WHOLE.'"', $parts['itemBody'], 'Save redraws the head and the form.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Item saved</div>', $html);
    }

    public function test_a_unit_added_redraws_the_units_in_place_at_the_page_of_them_the_person_had(): void
    {
        $this->signInHolding(['members.itemUnit.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $toteId = A::id('tote');
        $page = url('/admin/store/'.$toteId).'?unitsCursor=second';
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/units', 201, S::unit('unit', 'tote'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([S::unit('unit', 'tote')]));

        $this->call('POST', '/admin/store/'.$toteId.'/units', ['number' => '14', 'location' => 'Rack B'], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read('itemUnits'))->getContent();

        $units = InPlace::part($html, 'itemUnits');
        $this->assertStringContainsString('data-testid="unitNumber">14<', $units);
        $this->assertStringContainsString('data-mh-target="itemUnits" data-testid="addUnit"', $units, 'Add a unit stands in the card\'s head.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_units_save_comes_back_to_its_page_and_redraws_it_in_place(): void
    {
        $this->signInHolding(['members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $page = url('/admin/store/units/'.$unitId);
        $this->api->answer('PATCH', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['number' => '15', 'location' => 'Rack C']), 'holding' => null]);
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['number' => '15', 'location' => 'Rack C']), 'holding' => null]);

        $this->call('PATCH', '/admin/store/units/'.$unitId, ['number' => '15', 'location' => 'Rack C', 'drawnNumber' => '14', 'drawnLocation' => 'Rack B', 'etag' => self::TAG], [], [], InPlace::pressed(ShowUnit::UNIT, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowUnit::UNIT))->getContent();

        $parts = InPlace::parts($html, ShowUnit::UNIT);
        $this->assertStringContainsString('Unit 15', $parts['unitHead']);
        $this->assertStringContainsString('Rack C', $parts['unitDetails']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Unit saved</div>', $html);
    }

    public function test_a_unit_found_empty_acts_in_place_and_a_delete_refused_is_said_as_the_pages_notice(): void
    {
        $this->signInHolding(['members.itemUnit.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete', 'members.itemUnit.edit']);
        $unitId = A::id('unit');
        $page = url('/admin/store/units/'.$unitId);
        $this->api->answer('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty', 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 409, A::refusal('unitHeld', 'This unit is assigned, so it is deleted only once it is found empty.'));
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]);
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['retiredAt' => A::MOMENT]), 'holding' => null]);

        $this->call('POST', '/admin/store/units/'.$unitId.'/releases', ['idempotencyKey' => str_repeat('ab', 16), 'etag' => self::TAG], [], [], InPlace::pressed(ShowUnit::UNIT, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $emptied = (string) $this->get($page, InPlace::read(ShowUnit::UNIT))->getContent();
        $this->call('DELETE', '/admin/store/units/'.$unitId, ['etag' => self::TAG], [], [], InPlace::pressed(ShowUnit::UNIT, $page))->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read(ShowUnit::UNIT))->getContent();
        $deleted = $this->call('DELETE', '/admin/store/units/'.$unitId, ['etag' => self::TAG], [], [], InPlace::pressed(ShowUnit::UNIT, $page));

        $this->assertStringContainsString('data-testid="unitState">Free<', InPlace::part($emptied, 'unitDetails'));
        $this->assertStringNotContainsString('data-testid="done"', $emptied);
        $this->assertStringContainsString('This unit is assigned, so it is deleted only once it is found empty.', $refused, 'The refusal is said as the page\'s notice.');
        $this->assertStringContainsString('data-testid="retireUnit"', InPlace::part($refused, ShowUnit::HEAD), 'Delete stays in More.');
        $deleted->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/admin/store/'.A::id('tote')).'?from='.rawurlencode('/admin/store'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty'));
    }

    public function test_ending_a_recurring_item_acts_in_place_and_its_refusal_is_said_as_the_pages_notice(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('holding');
        $page = url('/admin/store/recurring/'.$id);
        $one = S::holding('holding', 'member', 'Sample Member', ['yours' => ['mayEnd' => true, 'renewal' => null]]);
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 400, A::refusal('malformed', 'This could not be ended. Try again in a minute.'));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, $one);
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, ['etag' => '"rc60c79964055e4a080178510c64aa198"', ...$one, 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null]);
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, ['etag' => '"rc60c79964055e4a080178510c64aa198"', ...$one, 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null]);

        $this->call('PUT', '/admin/store/recurring/'.$id.'/ending', ['etag' => self::TAG], [], [], InPlace::pressed(ShowRecurringItem::WHOLE, $page))->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read(ShowRecurringItem::WHOLE))->getContent();
        $this->call('PUT', '/admin/store/recurring/'.$id.'/ending', ['etag' => self::TAG], [], [], InPlace::pressed(ShowRecurringItem::WHOLE, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowRecurringItem::WHOLE))->getContent();

        $this->assertStringContainsString('This could not be ended. Try again in a minute.', $refused, 'The refusal is said as the page\'s notice.');
        $this->assertStringContainsString('data-testid="endRecurring"', InPlace::part($refused, ShowRecurringItem::HEAD), 'End stays where Save would.');
        $this->assertStringContainsString('data-testid="recurringNext"', InPlace::part($html, 'recurringFacts'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/recurringItems/'.$id.'/end'));
    }

    public function test_a_picture_sent_from_the_cards_file_chooser_is_drawn_in_the_card_and_its_refusal_stands_in_the_card(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $page = url('/admin/store/'.$toteId);
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 422, A::refusal('itemPictureLimitReached', 'An item has six pictures at most. Remove one first.'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1')]]));
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 201, self::picture('pic2'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]));

        $this->call('POST', '/admin/store/'.$toteId.'/pictures?fromCard=1', ['idempotencyKey' => str_repeat('ab', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('a.png', "\x89PNG\r\n\x1a\nseventh")], InPlace::pressed('itemPictures', $page))
            ->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read('itemPictures'))->getContent();
        $this->call('POST', '/admin/store/'.$toteId.'/pictures?fromCard=1', ['idempotencyKey' => str_repeat('cd', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('b.png', "\x89PNG\r\n\x1a\nsecond")], InPlace::pressed('itemPictures', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $added = (string) $this->get($page, InPlace::read('itemPictures'))->getContent();

        $this->assertStringContainsString('An item has six pictures at most. Remove one first.', InPlace::part($refused, 'itemPictures'), 'The refusal stands in the card the press was made on.');
        $this->assertSame(2, substr_count(InPlace::part($added, 'itemPictures'), 'data-testid="pictureEntry"'));
        $this->assertStringNotContainsString('data-testid="done"', $added, 'The new picture is in view: nothing more is said.');
    }

    public function test_the_pictures_act_in_place_and_add_pictures_save_redraws_them_from_the_modal(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $page = url('/admin/store/'.$toteId);
        $item = S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, $item);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic2'), self::picture('pic1')]]));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic2'), self::picture('pic1')]]));
        $this->api->answer('DELETE', '/api/v1/items/'.$toteId.'/pictures/'.A::id('pic1'), 204);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic2')]]));
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 422, A::refusal('itemPictureLimitReached', 'An item has six pictures at most. Remove one first.'));
        $this->api->answer('POST', '/api/v1/items/'.$toteId.'/pictures', 201, self::picture('pic3'));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic2'), self::picture('pic3')]]));

        $this->call('PUT', '/admin/store/'.$toteId.'/pictures/'.A::id('pic2').'/first', ['etag' => self::TAG], [], [], InPlace::pressed('itemPictures', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $first = (string) $this->get($page, InPlace::read('itemPictures'))->getContent();
        $this->call('DELETE', '/admin/store/'.$toteId.'/pictures/'.A::id('pic1'), [], [], [], InPlace::pressed('itemPictures', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $removed = (string) $this->get($page, InPlace::read('itemPictures'))->getContent();
        $this->call('POST', '/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => str_repeat('cd', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('b.png', "\x89PNG\r\n\x1a\nseventh")], InPlace::fromModal($page))
            ->assertRedirect($page.'/pictures/new');
        $refused = (string) $this->get($page.'/pictures/new')->getContent();
        $this->call('POST', '/admin/store/'.$toteId.'/pictures', ['idempotencyKey' => str_repeat('ef', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('c.png', "\x89PNG\r\n\x1a\nthird")], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $added = (string) $this->get($page, InPlace::read('itemPictures'))->getContent();

        $this->assertStringContainsString('data-testid="makeFirst" data-mh-target="itemPictures"', InPlace::part($first, 'itemPictures'));
        $this->assertStringNotContainsString('data-testid="done"', $first);
        $this->assertSame(1, substr_count(InPlace::part($removed, 'itemPictures'), 'data-testid="pictureEntry"'));
        $this->assertStringNotContainsString('data-testid="done"', $removed);
        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*An item has six pictures at most\. Remove one first\..*type="file"#s', $refused, 'A refusal draws the form again, in the modal, with the server\'s words.');
        $this->assertSame(2, substr_count(InPlace::part($added, 'itemPictures'), 'data-testid="pictureEntry"'));
        $this->assertStringNotContainsString('data-testid="done"', $added, 'The new picture is in view: nothing more is said.');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/items/'.$toteId.'/pictures'));
    }

    public function test_an_item_assigned_from_a_persons_page_closes_into_their_recurring_card_redrawn(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'members.recurringItem.view', 'members.recurringItem.create']);
        $personId = A::id('member');
        $page = url('/admin/people/'.$personId);
        $noPhoto = A::refusal('notFound', 'There is no such photo.');
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/privatePhoto', 404, $noPhoto);
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/privatePhoto', 404, $noPhoto);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/recurringItems', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/recurringItems', 202, ['recurringItem' => S::holding('holding', 'member', 'Sample Member'), 'charge' => null]);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/recurringItems', 200, A::list([S::holding('holding', 'member', 'Sample Member')]));

        $before = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'personRecurring');
        $this->call('POST', '/admin/people/'.$personId.'/recurringItems', ['itemPriceId' => A::id('toteM'), 'shownTotal' => '500 USD', 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read('personRecurring'))->getContent();

        $this->assertStringContainsString('data-mh-target="personRecurring" data-testid="giveItem"', $before);
        $this->assertStringContainsString('data-testid="personHolding"', InPlace::part($html, 'personRecurring'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Item assigned', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recurringItems'));
    }

    public function test_the_stores_pages_draw_each_control_a_person_may_not_use_disabled(): void
    {
        $toteId = A::id('tote');
        $unitId = A::id('unit');
        $holdingId = A::id('holding');
        $this->api->fallback('GET', '/api/v1/recurringItems/'.$holdingId.'/messages', 200, A::list([]));
        $this->assertControlsDisabledNotLeftOut('/admin/store', [PermissionKey::MembersItemUnitView], function (): void {
            $this->api->answer('GET', '/api/v1/items', 200, A::list([S::item('tote', 'Storage bin')]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/store/'.$toteId, [PermissionKey::MembersItemUnitView], function () use ($toteId): void {
            $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin', ['pictures' => [self::picture('pic1'), self::picture('pic2')]]));
            $this->api->answer('GET', '/api/v1/items/'.$toteId.'/units', 200, A::list([S::unit('unit', 'tote', ['state' => 'toClear']), S::unit('free', 'tote', ['number' => '15'])]));
            $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([S::holding('holding', 'member', 'Sample Member')]));
            $this->api->answer('GET', '/api/v1/items/'.$toteId.'/waitlistEntries', 200, A::list([self::entry('first', 'First Waiting', 'waiting', 1)]));
        }, ['unitHolder', 'openRecurring', 'saveAsNewView', 'listForm', 'apply', 'tourStart', 'discard', 'discardItem']);
        $expired = S::holding('holding', 'member', 'Sample Member', ['state' => 'expired', 'nextDueOn' => null]);
        foreach ([['etag' => '"r1b7e2d4c6a8f0e3d5c7b9a1e2f4d6c8b"', 'unit' => S::unit('unit', 'tote', ['state' => 'toClear']), 'holding' => $expired], ['etag' => '"r2c8f3e5d7b9a1f4e6d8c0b2a3e5f7d9c"', 'unit' => S::unit('unit', 'tote'), 'holding' => null]] as $read) {
            $this->assertControlsDisabledNotLeftOut('/admin/store/units/'.$unitId, [PermissionKey::MembersItemUnitView], function () use ($unitId, $read): void {
                $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, $read);
            }, ['discard', 'discardItem']);
        }
        $this->assertControlsDisabledNotLeftOut('/admin/store/recurring/'.$holdingId, [PermissionKey::MembersRecurringItemView], function () use ($holdingId): void {
            $this->api->answer('GET', '/api/v1/itemUnits/'.A::id('unit'), 200, ['etag' => self::UNIT_TAG, 'unit' => S::unit('unit', 'tote', ['state' => 'toClear']), 'holding' => null]);
            $this->api->answer('GET', '/api/v1/recurringItems/'.$holdingId, 200, S::holding('holding', 'member', 'Sample Member', ['state' => 'ended', 'nextDueOn' => null, 'endingAskedAt' => A::MOMENT, 'yours' => ['mayEnd' => true, 'renewal' => null]]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/store/'.$toteId, [PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit], function () use ($toteId): void {
            $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, S::item('tote', 'Storage bin'));
            $this->api->answer('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);
        }, ['discard', 'discardItem', 'addUnit', 'saveAsNewView', 'listForm', 'apply', 'tourStart']);
    }

    public function test_the_old_addresses_are_gone(): void
    {
        $this->signInHolding(self::ALL);

        $this->get('/admin/services')->assertNotFound();
        $this->get('/admin/services/new')->assertNotFound();
        $this->get('/admin/people/'.A::id('member').'/services/new')->assertNotFound();
    }
}
