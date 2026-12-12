<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The search of a Store item's recurring items (docs/design.md ADM-1, SVC-7), with the client faked: the
 * bar draws the search before its filters, Apply sends it to listRecurringItems by its name from the
 * address beside the item, and a person who may not see the holders' accounts of everyone is drawn it
 * disabled.
 */
final class ItemRecurringListBarTest extends AdminScreenTestCase
{
    /** Who opens an item's recurring items, with their fields. */
    private const array LISTS = ['members.itemWaitlistEntry.view', 'members.recurringItem.view', 'members.membership.view', 'members.freeMonthGrant.view'];

    public function test_the_bar_draws_the_search_before_the_filters(): void
    {
        $id = $this->item(self::LISTS);

        $html = (string) $this->get('/admin/store/'.$id)->assertOk()->getContent();

        $search = strpos($html, 'data-testid="listSearch"');
        $this->assertNotFalse($search, 'The bar draws the search.');
        $this->assertStringContainsString('name="search"', $html);
        $this->assertStringContainsString('placeholder="Name or email"', $html);
        $this->assertLessThan(strpos($html, 'data-testid="pill-state"'), $search);
        $this->assertStringNotContainsString('data-testid="listSearchDisabled"', $html);
    }

    public function test_apply_sends_the_search_from_the_address_and_redraws_in_place(): void
    {
        $id = $this->item(self::LISTS);

        $html = (string) $this->get('/admin/store/'.$id.'?search=ann+lee&state=active', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $this->assertSame([['search' => 'ann lee', 'itemId' => $id, 'state' => 'active', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/recurringItems'), 'query'));
        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('value="ann lee"', $parts[ListBar::PART], 'The address carries the search back into the bar.');
    }

    public function test_the_search_is_drawn_disabled_without_the_permission(): void
    {
        $id = $this->item(['members.itemWaitlistEntry.view', 'members.recurringItem.view']);

        $html = (string) $this->get('/admin/store/'.$id)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="listSearchDisabled"', $html);
        $this->assertSame([['returnTotalSize' => 'true']], array_map(static fn (array $call): array => array_diff_key($call['query'], ['itemId' => true]), $this->api->callsTo('GET', '/api/v1/recurringItems')));
    }

    /**
     * Sign in holding some permissions and answer an item without units and its empty list.
     *
     * @param  list<string>  $permissions  What the person holds.
     * @return string The item's id.
     */
    private function item(array $permissions): string
    {
        $this->signInHolding($permissions);
        $id = A::id('tote');
        $this->api->respond('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage bin', ['numbered' => false]));
        $this->api->respond('GET', '/api/v1/recurringItems', 200, A::list([]));

        return $id;
    }
}
