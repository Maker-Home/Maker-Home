<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\Item;
use App\Http\Controllers\Admin\Store\ChangeItem;
use App\Http\Controllers\Admin\Store\ShowItem;
use App\Http\Controllers\Admin\Store\ShowRecurringItem;
use App\Http\Controllers\Admin\Store\ShowUnit;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CallsMade;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The Store's record pages (docs/design.md SVC-1, SVC-3, SVC-4, SVC-12, ADM-1, D317), with the client faked:
 * an item's page, which is its form, under the record head, stepping through the Store; its Save, each call
 * sent only where it changed, the tax class first with its dialog, then the item's own fields with the tag
 * the call before answered, the prices whole as the old form sent them, and a later call refused after an
 * earlier one saved; every field disabled and never sent without the permission; a unit's page stepping
 * through its item's units, and a retired one; a recurring item's page stepping through the item's holders
 * under the list's filters, or going back to the page it was opened from, or Back alone where its neighbors
 * are refused; End, Unit is empty and a unit's Save going back to their page as it was opened, and Delete of a
 * unit going to its item's page with the way back the unit's page had, never to the unit; the new item's page
 * and its idempotency key; and where the item's page was opened from, kept by every link and form of it.
 */
final class StorePageTest extends AdminScreenTestCase
{
    use CallsMade;

    /** The item's tag as the page is drawn with it. */
    private const string TAG = '"re02f687e672d832ab93a10a88ae55fe3"';

    /** The item's tag as the first call of a save answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The item's tag as the second call of a save answers it. */
    private const string TAG_TWO = '"r1c2d3e4f5061728394a5b6c7d8e9f0a1"';

    /** Everything a person who runs the Store holds. */
    private const array MANAGER = ['members.item.create', 'members.item.edit', 'members.itemUnit.view', 'members.itemUnit.edit', 'members.itemUnit.create', 'members.itemUnit.delete',
        'members.itemWaitlistEntry.view', 'members.recurringItem.view', 'money.taxTable.view', 'money.taxClass.edit'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward')]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([S::certification('laser', 'Laser cutter')]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote').'/units', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote').'/waitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/recurringItems', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
    }

    public function test_the_items_page_is_its_form_under_the_head_with_its_sections_and_no_edit(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $head = InPlace::part($html, ShowItem::HEAD);
        $this->assertStringContainsString('<h1 class="page-title">Storage bin</h1>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/store" title="Back to Store" data-testid="back"', $head, 'Opened from nowhere, Back alone leads to the Store.');
        $this->assertMatchesRegularExpression('#<button[^>]*form="itemForm"[^>]*data-testid="save"[^>]*>Save</button>#', $head);
        foreach (['Details', 'Prices', 'Pictures', 'Units', 'Recurring', 'Waitlist'] as $section) {
            $this->assertStringContainsString('">'.$section.'<span class="mh-record-head__dot"', $head, 'The head links to '.$section.'.');
        }
        $this->assertStringNotContainsString('data-testid="editItem"', $html, 'There is no Edit.');
        $form = self::element($html, 'form[data-testid="itemForm"]');
        $this->assertSame('http://localhost/admin/store/'.A::id('tote'), $form->getAttribute('action'));
        $this->assertSame('A tote on the rack.', trim((string) self::element($html, 'textarea[name="description"]')->textContent));
        $this->assertSame(ChangeItem::drawn(Item::fromArray(S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']))), self::element($html, 'input[name="'.ChangeItem::DRAWN_ITEM.'"]')->getAttribute('value'));
        $this->assertTrue(self::element($html, '[data-testid="numberedField"]')->hasAttribute('disabled'), 'Numbered units is set when the item is made, drawn disabled.');
        $this->assertStringContainsString('data-testid="addUnit"', InPlace::part($html, 'itemUnits'), 'Add a unit stands on the Units card.');
        $this->assertStringContainsString('data-mh-record-renews', $head, 'The cards\' presses leave what is typed, and the form takes the new tag.');
    }

    public function test_an_item_opened_from_the_store_steps_through_it_and_every_link_of_it_keeps_the_address(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote').'/neighbors', 200, self::neighbors('fob', 'Key fob', 'pass', 'Day pass'));
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote').'/units', 200, ['nextCursor' => 'unitsNext'] + A::list([S::unit('unit', 'tote')]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, ['nextCursor' => 'holdersNext'] + A::list([S::holding('holding', 'member', 'Sample Member')]));
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/store');

        $html = (string) $this->get(self::page().'?'.$kept)->assertOk()->getContent();
        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET /api/v1/items/totexxxxxxxxxxxxxxxxxx include',
            'GET /api/v1/savedViews limit,mine,reportKey',
            'GET /api/v1/items/totexxxxxxxxxxxxxxxxxx/neighbors',
            'GET /api/v1/taxTable',
            'GET /api/v1/plans limit',
            'GET /api/v1/recurringItems itemId,limit',
            'GET /api/v1/recurringItems itemId,returnTotalSize',
        ], $this->callsMade(), 'The units and the waitlist come with the item.');

        $head = InPlace::part($html, ShowItem::HEAD);
        $this->assertStringContainsString('href="/admin/store" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/store/'.A::id('fob')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/store/'.A::id('pass')).'?'.$kept.'" rel="next"', $head);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items/'.A::id('tote').'/neighbors')[0]['query'], 'The Store draws no filter, so none is sent.');
        $this->assertSame(self::page().'?'.$kept, self::element($html, 'form[data-testid="itemForm"]')->getAttribute('action'), 'The form keeps where the page was opened from.');
        $back = rawurlencode('/admin/store/'.A::id('tote').'?'.$kept);
        $this->assertStringContainsString('href="'.url('/admin/store/units/'.A::id('unit')).'?from='.$back.'" data-testid="unitNumber"', $html, 'A unit\'s page is given this page as it was opened.');
        $this->assertStringContainsString('href="'.url('/admin/store/recurring/'.A::id('holding')).'?from='.$back.'" data-testid="openRecurring"', $html, 'So is a recurring item\'s.');
        $this->assertStringContainsString(self::page().'?'.$kept.'&amp;unitsCursor=unitsNext', $html, 'The pages of the units keep it.');
        $this->assertStringContainsString(self::page().'?'.$kept.'&amp;cursor=holdersNext', $html, 'So do the pages of the recurring items.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="from" value="/admin/store">#', $html, 'The bar\'s form carries it.');
    }

    public function test_a_unit_opened_from_its_items_units_steps_through_them(): void
    {
        $this->signInHolding(self::MANAGER);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote').'/units/'.$unitId.'/neighbors', 200, self::neighbors('twelve', '12', 'fifteen', '15'));
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/store/'.A::id('tote'));

        $html = (string) $this->get('/admin/store/units/'.$unitId.'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, ShowUnit::HEAD);
        $this->assertStringContainsString('href="/admin/store/'.A::id('tote').'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/store/units/'.A::id('twelve')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/store/units/'.A::id('fifteen')).'?'.$kept.'" rel="next"', $head);
        $this->assertSame(url('/admin/store/units/'.$unitId).'?'.$kept, self::element($head, 'details#retireUnit form')->getAttribute('action'), 'Delete keeps where the page was opened from.');
        $this->assertSame(url('/admin/store/units/'.$unitId).'?'.$kept, self::element($html, 'form#'.ShowUnit::FORM_ID)->getAttribute('action'), 'So does the form.');
        $this->assertStringContainsString('data-testid="retireUnit"', $head, 'Delete of a unit nobody holds stands in More.');
    }

    public function test_a_recurring_item_opened_from_the_holders_list_steps_under_its_filters(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('holding');
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member', ['yours' => ['mayEnd' => true, 'renewal' => null]]));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id.'/neighbors', 200, self::neighbors('first', 'First Holder', 'last', 'Last Holder'));
        $address = '/admin/store/'.A::id('tote').'?state=active';
        $kept = ListAddress::FIELD.'='.rawurlencode($address);

        $html = (string) $this->get('/admin/store/recurring/'.$id.'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, ShowRecurringItem::HEAD);
        $this->assertStringContainsString('<h1 class="page-title">Storage bin: Sample Member</h1>', $head);
        $this->assertStringContainsString('href="'.e($address).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/store/recurring/'.A::id('last')).'?'.$kept.'" rel="next"', $head);
        $this->assertSame(['itemId' => A::id('tote'), 'state' => 'active'], $this->api->callsTo('GET', '/api/v1/recurringItems/'.$id.'/neighbors')[0]['query'], 'The neighbors are read under the list\'s filters.');
        $this->assertStringContainsString('data-testid="endRecurring"', $head, 'End stands where Save would.');
        $this->assertStringContainsString('action="'.url('/admin/store/recurring/'.$id).'/ending?'.$kept.'"', $html, 'It keeps where the page was opened from.');
    }

    public function test_a_recurring_item_opened_from_a_persons_page_goes_back_there(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('holding');
        $person = url('/admin/people/'.A::id('member'));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member'));

        $this->get('/admin/store/recurring/'.$id, ['Referer' => $person])->assertRedirect(url('/admin/store/recurring/'.$id).'?from='.rawurlencode('/admin/people/'.A::id('member')));
        $html = (string) $this->get('/admin/store/recurring/'.$id.'?from='.rawurlencode('/admin/people/'.A::id('member')))->assertOk()->getContent();

        $this->assertStringContainsString('href="/admin/people/'.A::id('member').'" title="Back to the page you came from" data-testid="back"', InPlace::part($html, ShowRecurringItem::HEAD));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recurringItems/'.$id.'/neighbors'), 'A person\'s page is no list to step through.');
    }

    public function test_a_recurring_item_whose_neighbors_are_refused_draws_back_alone_to_the_list(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('holding');
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id.'/neighbors', 403, A::refusal('permissionMissing', 'You don\'t have permission to do that.'));
        $address = '/admin/store/'.A::id('tote').'?state=active';

        $html = (string) $this->get('/admin/store/recurring/'.$id.'?'.ListAddress::FIELD.'='.rawurlencode($address))->assertOk()->getContent();

        $head = InPlace::part($html, ShowRecurringItem::HEAD);
        $this->assertStringContainsString('href="'.e($address).'" title="Back to Storage bin" data-testid="back"', $head);
        $this->assertStringNotContainsString('rel="prev"', $head, 'No neighbors are drawn.');
        $this->assertStringNotContainsString('rel="next"', $head);
    }

    public function test_end_and_unit_is_empty_go_back_to_the_recurring_items_page_as_it_was_opened(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('holding');
        $unitId = A::id('unit');
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/store/'.A::id('tote').'?state=active');
        $this->api->answer('POST', '/api/v1/recurringItems/'.$id.'/end', 200, S::holding('holding', 'member', 'Sample Member', ['endingAskedAt' => A::MOMENT]));
        $this->api->answer('POST', '/api/v1/itemUnits/'.$unitId.'/confirmEmpty', 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);

        $this->put('/admin/store/recurring/'.$id.'/ending?'.$kept, ['etag' => self::TAG])->assertRedirect('/admin/store/recurring/'.$id.'?'.$kept);
        $this->post('/admin/store/units/'.$unitId.'/releases?'.$kept, ['fromHolding' => $id, 'idempotencyKey' => str_repeat('ab', 16), 'etag' => self::TAG])
            ->assertRedirect('/admin/store/recurring/'.$id.'?'.$kept);
    }

    public function test_a_units_save_goes_back_to_its_page_as_it_was_opened(): void
    {
        $this->signInHolding(self::MANAGER);
        $unitId = A::id('unit');
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/store/'.A::id('tote'));
        $this->api->answer('PATCH', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['location' => 'Rack C']), 'holding' => null, 'paid' => false]);

        $this->patch('/admin/store/units/'.$unitId.'?'.$kept, ['number' => '14', 'location' => 'Rack C', 'drawnNumber' => '14', 'drawnLocation' => 'Rack B', 'etag' => self::TAG])
            ->assertRedirect('/admin/store/units/'.$unitId.'?'.$kept);
    }

    public function test_delete_goes_to_the_items_page_with_the_way_back_the_unit_was_opened_with_never_to_the_unit(): void
    {
        $this->signInHolding(self::MANAGER);
        $unitId = A::id('unit');
        $retired = ['etag' => '"r4e133b259b7b204fea4424f62eeba324"', 'unit' => S::unit('unit', 'tote', ['retiredAt' => A::MOMENT]), 'holding' => null, 'paid' => false];
        $item = '/admin/store/'.A::id('tote').'?'.ListAddress::FIELD.'='.rawurlencode('/admin/store');
        $person = '/admin/people/'.A::id('member');
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 200, $retired);
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 200, $retired);
        $this->api->answer('DELETE', '/api/v1/itemUnits/'.$unitId, 200, $retired);

        $this->delete('/admin/store/units/'.$unitId.'?'.ListAddress::FIELD.'='.rawurlencode($item), ['etag' => self::TAG])->assertRedirect($item);
        $this->delete('/admin/store/units/'.$unitId.'?'.ListAddress::FIELD.'='.rawurlencode($person), ['etag' => self::TAG])
            ->assertRedirect('/admin/store/'.A::id('tote').'?'.ListAddress::FIELD.'='.rawurlencode($person));
        $this->delete('/admin/store/units/'.$unitId, ['etag' => self::TAG])->assertRedirect($item);
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin', ['description' => 'A tote on the rack.']));
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());

        $this->patch(self::page(), $fields)->assertRedirect(self::page())->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');

        $this->assertSame([], $this->changes(), 'Nothing is sent, and no dialog is asked.');
    }

    public function test_a_name_changed_sends_change_item_alone_with_every_field_as_the_old_form_did_and_the_pages_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->answer('PATCH', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Big bin'));

        $this->patch(self::page(), ['name' => 'Big bin'] + $fields)->assertRedirect(self::page())->assertSessionHas(AdminFeedback::DONE, 'Big bin was saved.');

        $this->assertSame(['PATCH /api/v1/items/'.A::id('tote')], $this->changes(), 'The tax class, left as drawn, is not sent.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/items/'.A::id('tote'))[0];
        $this->assertSame(['name' => 'Big bin', 'description' => null, 'prices' => [['term' => 'monthly', 'price' => 500], ['term' => 'yearly', 'price' => 5000]], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 14 * 86400, 'offered' => true, 'shownInStore' => true, 'includedUnits' => []], $sent['body'], 'Every field goes, the prices whole, so a price kept keeps its id.');
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_a_price_added_and_one_removed_are_sent_whole(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->answer('PATCH', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $prices = is_array($fields['prices'] ?? null) ? $fields['prices'] : [];
        unset($prices[1]);
        $prices[2] = ['term' => 'monthly', 'amount' => '7.50'];

        $this->patch(self::page(), ['prices' => $prices] + $fields)->assertRedirect(self::page());

        $this->assertSame([['term' => 'monthly', 'price' => 500], ['term' => 'monthly', 'price' => 750]], $this->api->callsTo('PATCH', '/api/v1/items/'.A::id('tote'))[0]['body']['prices'] ?? null,
            'The price kept goes as it was, the one removed is left out, and the new one is added.');
    }

    public function test_a_tax_class_changed_asks_the_dialog_over_the_page_before_anything_is_saved_then_goes_first_and_the_item_takes_its_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('tote');
        $opened = self::page().'?from='.rawurlencode('/admin/people/'.A::id('member'));
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage bin'));
        $fields = self::fieldsOf((string) $this->get($opened)->assertOk()->getContent());
        $this->api->answer('PATCH', '/api/v1/items/'.$id, 200, ['etag' => self::TAG_TWO] + S::item('tote', 'Big bin'));

        $this->api->answer('PUT', '/api/v1/items/'.$id.'/taxClass', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('PUT', '/api/v1/items/'.$id.'/taxClass', 200, ['etag' => self::TAG_ONE] + S::item('tote', 'Storage bin', ['taxClassKey' => 'supplies']));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from($opened)->patch($opened, ['name' => 'Big bin', 'taxClassKey' => 'supplies', 'advisedBy' => 'Our accountant'] + $fields)->assertRedirect($opened);

        $this->assertSame(['operationId' => 'setItemTaxClass', 'pathParameters' => ['itemId' => $id]], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'] ?? null);
        $this->assertSame(['PUT /api/v1/items/'.$id.'/taxClass'], $this->changes(), 'Nothing is saved before the dialog, which is drawn over the page as it was opened.');
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->assertIsString($dialog['sendTo'] ?? null);
        $this->from($opened)->call('PATCH', $dialog['sendTo'], [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect($opened);

        $this->assertSame(['PUT /api/v1/items/'.$id.'/taxClass', 'PUT /api/v1/items/'.$id.'/taxClass', 'PATCH /api/v1/items/'.$id], $this->changes(), 'The item is sent only once the person confirmed it is them, and the answer leads back to the page as it was opened.');
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'Our accountant'], $this->api->callsTo('PUT', '/api/v1/items/'.$id.'/taxClass')[1]['body']);
        $this->assertSame(self::TAG, $this->api->callsTo('PUT', '/api/v1/items/'.$id.'/taxClass')[1]['headers']['If-Match'] ?? null);
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PATCH', '/api/v1/items/'.$id)[0]['headers']['If-Match'] ?? null, 'The item goes with the tag the tax class answered.');
    }

    public function test_the_item_refused_after_the_tax_class_saved_says_the_other_changes_were_saved_and_keeps_what_was_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('tote');
        $words = 'Give a shorter name.';
        $classed = ['etag' => self::TAG_ONE] + S::item('tote', 'Storage bin', ['taxClassKey' => 'supplies']);
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage bin'));
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, $classed);
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->answer('PUT', '/api/v1/items/'.$id.'/taxClass', 200, $classed);
        $this->api->answer('PATCH', '/api/v1/items/'.$id, 400, A::refusal('malformed', $words, ['name' => $words]));

        $this->patch(self::page(), ['name' => 'A name far too long', 'taxClassKey' => 'supplies'] + $fields)->assertRedirect(self::page());

        $page = $this->get(self::page())->assertOk();
        $html = (string) $page->getContent();
        $page->assertSee('data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', false)->assertSee($words);
        $this->assertSame('A name far too long', self::element($html, 'input[name="name"]')->getAttribute('value'), 'What was typed is kept.');
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html, 'The tag is the item\'s as it now stands.');
        $this->assertSame('supplies', self::element($html, 'input[name="'.ChangeItem::DRAWN_TAX_CLASS.'"]')->getAttribute('value'), 'What it was drawn with is the item as it now stands.');
    }

    public function test_without_the_permission_to_change_items_every_field_and_save_are_disabled_and_nothing_is_sent(): void
    {
        $this->signInHolding(['members.itemUnit.view', 'money.taxTable.view']);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, ShowItem::HEAD), 'save');
        foreach (['itemFacts', 'itemPrices'] as $group) {
            $fieldset = self::element($html, '[data-testid="'.$group.'"]');
            $this->assertTrue($fieldset->hasAttribute('disabled'), $group.' is disabled.');
            $this->assertStringContainsString(NoPermission::WORDS, (string) $fieldset->textContent, $group.' says why.');
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'No list of what includes its units is read.');

        $this->patch(self::page(), ['name' => 'Big bin', 'taxClassKey' => 'supplies', 'prices' => [['term' => 'monthly', 'amount' => '1']], 'takenBy' => 'anyone', 'gracePeriodDays' => '1'] + self::fieldsOf($html))
            ->assertRedirect(self::page())->assertSessionHas('admin.refusal.message', NoPermission::WORDS);
        $this->assertSame([], $this->changes(), 'What is posted anyway is answered as its disabled controls, and nothing is sent.');
    }

    public function test_without_the_permission_to_set_the_tax_class_it_is_drawn_disabled_and_never_sent(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit', 'money.taxTable.view']);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'select[name="taxClassKey"]')->hasAttribute('disabled'));
        $this->assertStringContainsString(NoPermission::WORDS, (string) self::element($html, '[data-testid="taxClassField"]')->textContent);
        $this->api->answer('PATCH', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Big bin'));
        $this->patch(self::page(), ['name' => 'Big bin'] + self::fieldsOf($html))->assertRedirect(self::page());
        $this->assertSame(['PATCH /api/v1/items/'.A::id('tote')], $this->changes());
    }

    public function test_a_new_items_tax_class_chosen_anyway_by_a_person_who_may_not_set_it_makes_no_item_and_says_so(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit', 'money.taxTable.view']);

        $this->post('/admin/store', ['idempotencyKey' => str_repeat('k', 32), 'name' => 'Storage bin', 'donation' => '0', 'numbered' => '1', 'takenBy' => 'membersInGoodStanding',
            'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14', 'taxClassKey' => 'supplies'])
            ->assertRedirect('/admin/store/new')->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'No item is made without the class chosen.');
    }

    public function test_units_the_items_read_does_not_offer_say_the_admin_may_not_see_them(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote').'/units', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'members.itemUnit.view'));

        $units = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), 'itemUnits');

        $this->assertStringContainsString('You do not have permission to see this item\'s units.', $units);
        $this->assertStringNotContainsString(IncludeStatus::Failed->sentence(), $units);
    }

    public function test_a_retired_unit_has_no_save_and_no_more_and_its_fields_are_disabled(): void
    {
        $this->signInHolding(self::MANAGER);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote', ['retiredAt' => A::MOMENT]), 'holding' => null, 'paid' => false]);

        $html = (string) $this->get('/admin/store/units/'.$unitId)->assertOk()->getContent();

        $head = InPlace::part($html, ShowUnit::HEAD);
        $this->assertStringNotContainsString('data-testid="save"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertTrue(self::element($html, '[data-testid="unitFields"]')->hasAttribute('disabled'));
    }

    public function test_without_the_permission_a_units_fields_save_and_delete_are_drawn_disabled(): void
    {
        $this->signInHolding(['members.itemUnit.view']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/itemUnits/'.$unitId, 200, ['etag' => '"r354318853f47b3cf5c5c7f49a8cebafe"', 'unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);

        $viewer = (string) $this->get('/admin/store/units/'.$unitId)->assertOk()->getContent();
        InPlace::assertDisabledIn(InPlace::part($viewer, ShowUnit::HEAD), 'save');
        InPlace::assertDisabledIn(InPlace::part($viewer, ShowUnit::HEAD), 'retireUnit');
        $this->assertStringContainsString(NoPermission::WORDS, (string) self::element($viewer, '[data-testid="unitFields"]')->textContent);
    }

    public function test_new_item_sends_its_key_and_a_refusal_comes_back_with_what_was_typed_and_the_same_key(): void
    {
        $this->signInHolding(self::MANAGER);
        $html = (string) $this->get('/admin/store/new')->assertOk()->getContent();
        $key = (string) self::element($html, 'input[name="idempotencyKey"]')->getAttribute('value');
        $form = ['idempotencyKey' => $key, 'name' => 'Storage bin', 'donation' => '0', 'numbered' => '1', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14'];
        $this->api->answer('POST', '/api/v1/items', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));
        $this->api->answer('POST', '/api/v1/items', 201, S::item('tote', 'Storage bin'));

        $this->post('/admin/store', $form)->assertRedirect('/admin/store/new');
        $again = (string) $this->get('/admin/store/new')->assertOk()->assertSee('The member system is not answering. Try again in a minute.')->getContent();
        $this->assertSame('Storage bin', self::element($again, 'input[name="name"]')->getAttribute('value'), 'What was typed comes back.');
        $this->assertSame($key, self::element($again, 'input[name="idempotencyKey"]')->getAttribute('value'), 'So does the key, since whether the item was made is not known.');
        $this->post('/admin/store', $form)->assertRedirect('/admin/store/'.A::id('tote'))->assertSessionHas(AdminFeedback::DONE, 'Storage bin was added. Add its units next.');

        $this->assertSame([$key, $key], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/items')));
    }

    /**
     * A read of a record's neighbors, the one before and the one after, second of three.
     *
     * @param  string  $before  The word of the one before.
     * @param  string  $beforeName  Its name.
     * @param  string  $after  The word of the one after.
     * @param  string  $afterName  Its name.
     * @return array<string, mixed>
     */
    private static function neighbors(string $before, string $beforeName, string $after, string $afterName): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id($before), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $beforeName],
            'next' => ['id' => A::id($after), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $afterName],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    /**
     * The item's page, the address its form is sent to.
     */
    private static function page(): string
    {
        return 'http://localhost/admin/store/'.A::id('tote');
    }

    /**
     * What the browser sends of the form as drawn: every field not disabled, a box or a choice only where it
     * is checked, nothing of a row's template, and neither its method nor its token, which the test's own call
     * carries.
     *
     * @param  string  $html  The item's page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="itemForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
                || $type === 'submit' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * The one element of a page that a selector finds.
     *
     * @param  string  $html  The page.
     * @param  string  $selector  The selector.
     */
    private static function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($element, 'The page draws '.$selector.'.');

        return $element;
    }

    /**
     * The calls that change something, in the order they were sent.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET' && ! str_contains($call['path'], 'Reauthentications'))));
    }
}
