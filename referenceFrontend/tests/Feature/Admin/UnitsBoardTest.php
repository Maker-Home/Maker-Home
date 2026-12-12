<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The units board (docs/design.md SVC-14, W-138), with the client faked: each item with numbered units is a
 * card headed by how many of its units stand in each state, its units tiles in their state's tone, a unit
 * out of use faded, each leading to its unit's page with the board as its way back; the bar's Item, State and
 * Location stay in the address and are sent as the list's filters; a card with no unit under them says so;
 * and the menu draws Units disabled for a person who may not list units.
 */
final class UnitsBoardTest extends AdminScreenTestCase
{
    /** Who opens the board. */
    private const array VIEWER = ['members.itemUnit.view'];

    public function test_each_item_is_a_card_of_its_units_as_tiles_in_their_states_tone_with_its_counts(): void
    {
        $this->board();

        $page = $this->get('/admin/store/units');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Units', 'Ops Settings');
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['Storage bin', '1 paid', '1 overdue', '1 to clear', '0 offered', '1 free', '1 out of use', '2 waiting'], false);
        $this->assertMatchesRegularExpression('#class="mh-tile mh-tile--success" data-state="paid" href="[^"]*/admin/store/units/'.A::id('paid').'\?from='.preg_quote(rawurlencode('/admin/store/units'), '#').'"#', $html, 'A tile leads to its unit, with the board as its way back.');
        $this->assertStringContainsString('class="mh-tile mh-tile--warning"', $html);
        $this->assertStringContainsString('class="mh-tile mh-tile--danger"', $html);
        $this->assertStringContainsString('class="mh-tile mh-tile--neutral mh-tile--muted"', $html, 'A unit out of use is faded.');
        $this->assertStringContainsString('class="mh-tiles mh-tiles--compact"', $html);
        $page->assertSeeInOrder(['data-testid="unitTile"', 'Rack A', '>11<', 'Sample Member', 'Rack B', '>12<', 'Overdue'], false);
        $this->assertSame([['limit' => '200', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/items/'.A::id('tote').'/units'), 'query'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items/'.A::id('blade').'/units'), 'An item with no numbered units has no card.');
    }

    public function test_each_pill_is_kept_in_the_address_and_sent_as_its_filter_and_an_item_with_none_says_so(): void
    {
        $this->board([]);

        $html = (string) $this->get('/admin/store/units?itemId='.A::id('tote').'&state=toClear&location='.rawurlencode('Rack B'), InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $this->assertSame([['state' => 'toClear', 'location' => 'Rack B', 'limit' => '200', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/items/'.A::id('tote').'/units'), 'query'));
        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('value="Rack B"', $parts[ListBar::PART], 'The address carries the location back into the bar.');
        $this->assertStringContainsString('data-testid="noUnits"', $html, 'A card with no unit under the filters says so.');
    }

    public function test_the_menu_draws_units_disabled_for_a_person_who_may_not_list_units(): void
    {
        $this->signInHolding(['members.item.edit']);
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/store'), 'Units');
    }

    /**
     * Sign in as a person who may list units, and answer two items, one with numbered units and its units.
     *
     * @param  ?list<array<string, mixed>>  $units  The units the list answers; null for one in each state but offered.
     */
    private function board(?array $units = null): void
    {
        $this->signInHolding(self::VIEWER);
        $counts = ['paid' => 1, 'overdue' => 1, 'toClear' => 1, 'offered' => 0, 'free' => 1, 'outOfUse' => 1];
        $this->api->respond('GET', '/api/v1/items', 200, A::list([
            S::item('tote', 'Storage bin', ['waitlistLength' => 2, 'unitsByState' => $counts]),
            S::item('blade', 'Spare blade', ['numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null]),
        ]));
        $this->api->respond('GET', '/api/v1/items/'.A::id('tote').'/units', 200, A::list($units ?? [
            S::unit('paid', 'tote', ['etag' => '"r8907c5872aa0e5aa55bd0a6a6be6e722"', 'number' => '11', 'location' => 'Rack A', 'state' => 'paid', 'holder' => A::personSummary('member', 'Sample Member')]),
            S::unit('late', 'tote', ['number' => '12', 'location' => 'Rack B', 'state' => 'overdue']),
            S::unit('clear', 'tote', ['etag' => '"r1ba0eaa67c4ef9b4b65fe3b26f2fdcb5"', 'number' => '13', 'location' => 'Rack B', 'state' => 'toClear', 'clearBy' => S::day('+25 days')]),
            S::unit('free', 'tote', ['number' => '14', 'location' => 'Rack B']),
            S::unit('gone', 'tote', ['etag' => '"r8aaf7fa73f2d76b87e4cf4e4d1f3f48f"', 'number' => '15', 'location' => 'Rack C', 'state' => 'outOfUse', 'retiredAt' => A::MOMENT]),
        ]));
    }
}
