<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Events\EventChangeRequestList;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Routing\Router;

/**
 * The registered lists keep a route's lists by their operation (docs/design.md ADM-1): one page may hold more
 * than one list, as an item's page holds its units and the people who hold it. Each is named by its route and
 * its operation; an address of the page is read as either list, each by its own reader, and a record's page
 * that names its list by both steps through that list alone. A route never holds two lists of one operation,
 * nor two with a report.
 */
final class ListRegistryTest extends AdminScreenTestCase
{
    /** An item's id, as the item's page takes it. */
    private const string ITEM = 'Kq7mZx2Nv8Rt4Lp6Wd3Hs9';

    public function test_a_route_holds_its_lists_by_their_operation_and_a_record_page_steps_through_the_one_it_names(): void
    {
        $lists = new ListRegistry($this->app->make(Router::class));
        $holders = new ListDeclaration('admin.store.show', 'listRecurringItems', EventChangeRequestList::class, 'recurringItemList', filters: [
            ListFilter::record('itemId', 'Item', null)->setElsewhere(),
            ListFilter::choice('state', 'Status', ['active' => 'Active']),
        ], routeParameters: ['itemId']);
        $units = new ListDeclaration('admin.store.show', 'listItemUnits', filters: [ListFilter::record('itemId', 'Item', null)->setElsewhere()], routeParameters: ['itemId']);
        $lists->add($holders);
        $lists->add($units);
        $address = '/admin/store/'.self::ITEM.'?state=active';

        $this->assertSame([$holders, $units], [$lists->named('admin.store.show', 'listRecurringItems'), $lists->named('admin.store.show', 'listItemUnits')]);
        $this->assertSame(['listRecurringItems', 'listItemUnits'], array_map(static fn (ListAddress $read): string => $read->list->operation, $lists->allAt($address)));
        $this->assertSame(['active', self::ITEM], [$lists->at($address, 'admin.store.show', 'listRecurringItems')?->query->get('state'), $lists->at($address, 'admin.store.show', 'listRecurringItems')?->query->get('itemId')]);
        $this->assertSame([null, self::ITEM], [$lists->at($address, 'admin.store.show', 'listItemUnits')?->query->get('state'), $lists->at($address, 'admin.store.show', 'listItemUnits')?->query->get('itemId')], 'Each list reads the address by its own reader.');
        $this->assertSame($holders, $lists->steppable($address, 'admin.store.show', 'listRecurringItems')?->list);
        $this->assertNull($lists->steppable($address, 'admin.store.show', 'listItemUnits'), 'A list registered with no read of neighbors is not stepped through, though its route holds one that is.');
        $this->assertNull($lists->at($address, 'admin.store.show', 'listItemWaitlistEntries'), 'An operation the route holds no list of names nothing.');
        $this->assertNull($lists->at('/admin/store', 'admin.store.show', 'listRecurringItems'), 'An address of another page names neither.');
    }

    public function test_a_route_never_holds_two_lists_of_one_operation_nor_two_with_a_report(): void
    {
        $lists = new ListRegistry($this->app->make(Router::class));
        $lists->add(new ListDeclaration('admin.store.index', 'listItems', report: 'itemList'));
        foreach (['listItems' => new ListDeclaration('admin.store.index', 'listItems'), 'a second report' => new ListDeclaration('admin.store.index', 'listItemsAgain', report: 'otherList')] as $case => $second) {
            try {
                $lists->add($second);
                $this->fail("{$case}: refused.");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('admin.store.index', $refused->getMessage(), $case);
            }
        }
        $lists->add(new ListDeclaration('admin.store.index', 'listItemsAgain'));
        $this->assertSame('listItemsAgain', $lists->named('admin.store.index', 'listItemsAgain')->operation);
        $this->expectException(\LogicException::class);
        $lists->named('admin.store.index', 'listItemUnits');
    }
}
