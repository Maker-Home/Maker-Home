<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\Facades\Blade;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ItemAnswers as S;

/**
 * A list on a record's page, whose route takes the record's id (docs/design.md ADM-1, REP-3, REP-7): the
 * registered lists find it by the route's own pattern, its parameter held to the route's `where`; the
 * record's filter is taken from the path alone, and a value of it in the query is mended away; every
 * address the bar builds carries it; Views lists only the views saved on that record's page; and Export
 * exports that record's rows alone. A route parameter that names no filter set elsewhere is a fault of
 * the code. The Store item's recurring items stand for every such list.
 */
final class ListBarRouteParametersTest extends AdminScreenTestCase
{
    /** The record's id the route takes. */
    private const string CODE = 'Kq7mZx2Nv8Rt4Lp6Wd3Hs9Jb';

    /** Who opens an item's recurring items, with their fields, and runs reports. */
    private const array LISTS = ['members.recurringItem.list', 'members.membership.view', 'reports.report.run'];

    public function test_every_address_the_bar_builds_carries_the_routes_parameters(): void
    {
        $this->signInHolding(['money.discountCode.view']);
        $list = new ListDeclaration('admin.discountCodes.claims', 'listDiscountCodeClaims', filters: [
            ListFilter::record('discountCodeId', 'Discount code', null)->setElsewhere(),
            ListFilter::choice('state', 'Status', ['counts' => 'Counts', 'released' => 'Released'])->shownFromStart(),
            ListFilter::text('orderReference', 'Order'),
        ], views: [new BuiltInView('Released', ['state' => 'released'])], routeParameters: ['discountCodeId']);
        $at = 'http://localhost/admin/discountCodes/'.self::CODE.'/claims';
        $bars = app(ListBars::class);
        $query = ListReader::read($list, ['state' => 'counts', 'orderReference' => 'ORDER-1'], ['discountCodeId' => self::CODE]);

        $html = Blade::render('<x-list-bar :bar="$bar" label="Claims" />', ['bar' => $bars->bar($list, $query)]);

        $this->assertStringContainsString('<form method="get" action="'.$at.'"', $html);
        $this->assertStringContainsString('href="'.$at.'?state=counts" data-mh-bar-remove>Remove filter</a>', $html);
        $this->assertStringContainsString('href="'.$at.'" data-testid="clearAll"', $html);
        $this->assertStringContainsString('<a class="mh-bar__choice" href="'.$at.'?state=released&amp;view=built-in-released" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn" >Released<span class="mh-bar__builtIn" title="Built-in view.', $html);
        $this->assertStringNotContainsString('name="discountCodeId"', $html, 'The record has no pill, no line and no hidden field.');
        $this->assertSame($at.'?state=counts&orderReference=ORDER-1', $bars->mended($list, ['state' => 'counts', 'orderReference' => 'ORDER-1', 'bogus' => '1'], $query, null));
        $this->assertNull($bars->mended($list, ['state' => 'counts', 'orderReference' => 'ORDER-1'], $query, null));
        $this->assertSame($at.'?state=counts&orderReference=ORDER-1', $bars->address($list, $query, null));
    }

    public function test_the_registered_lists_read_a_records_page_by_its_routes_pattern(): void
    {
        $lists = app(ListRegistry::class);
        $id = A::id('tote');

        $read = $lists->at('/admin/store/'.$id.'?state=active&itemId='.A::id('other'));

        $this->assertNotNull($read);
        $this->assertSame('admin.store.show', $read->list->routeName);
        $this->assertSame(['itemId' => $id], $read->routeParameters);
        $this->assertSame(['itemId' => $id, 'state' => 'active'], $read->query->values, 'The record is taken from the path alone.');
        $this->assertNull($lists->at('/admin/store/short'), 'A parameter the route\'s pattern refuses names no list.');
        $this->assertNull($lists->steppable('/admin/store/'.$id), 'No record\'s page steps through it.');
    }

    public function test_a_route_parameter_with_no_filter_set_elsewhere_is_a_fault(): void
    {
        $this->expectException(\LogicException::class);

        app(ListRegistry::class)->add(new ListDeclaration('admin.store.show', 'listRecurringItems', filters: [ListFilter::text('state', 'Status')], routeParameters: ['itemId']));
    }

    public function test_the_records_filter_is_taken_from_the_path_and_mended_out_of_the_query(): void
    {
        $this->signInHolding(self::LISTS);
        $id = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage tote', ['numbered' => false]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([]));

        $this->get('/admin/store/'.$id.'?itemId='.A::id('other').'&state=active')->assertRedirect('http://localhost/admin/store/'.$id.'?state=active');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recurringItems'), 'The address is mended before the list is read.');
        $html = (string) $this->get('/admin/store/'.$id.'?state=active')->assertOk()->getContent();

        $this->assertSame([['itemId' => $id, 'state' => 'active']], array_column($this->api->callsTo('GET', '/api/v1/recurringItems'), 'query'));
        $this->assertStringNotContainsString('name="itemId"', $html, 'The bar draws nothing for the record.');
        $this->assertStringContainsString('data-testid="noRecurringMatch"', $html);
    }

    public function test_views_lists_the_views_saved_on_this_records_page_alone(): void
    {
        $this->signInHolding(self::LISTS);
        $id = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage tote', ['numbered' => false]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([
            self::savedView('here', 'Late here', ['itemId' => $id, 'state' => 'grace']),
            self::savedView('there', 'Late there', ['itemId' => A::id('other'), 'state' => 'grace']),
            self::savedView('report', 'Every item', ['state' => 'grace']),
        ]));

        $html = (string) $this->get('/admin/store/'.$id)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="view-'.A::id('here').'"', $html);
        $this->assertStringNotContainsString('data-testid="view-'.A::id('there').'"', $html, 'A view saved on another item\'s page is not listed here.');
        $this->assertStringNotContainsString('data-testid="view-'.A::id('report').'"', $html, 'A view saved without the item is not listed here.');
        $this->assertStringContainsString('href="http://localhost/admin/store/'.$id.'?state=grace&amp;view='.A::id('here').'"', $html, 'The view opens this item\'s page with its other fields.');
    }

    public function test_export_on_a_records_page_sends_the_records_id_with_the_lists_filters(): void
    {
        $this->signInHolding(self::LISTS);
        $id = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$id, 200, S::item('tote', 'Storage tote', ['numbered' => false]));
        $this->api->answer('GET', '/api/v1/recurringItems', 200, A::list([]));

        $html = (string) $this->get('/admin/store/'.$id.'?billedBy=here')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<form method="post" action="http://localhost/admin/reports/recurringItemList/export"(.*?)</form>#s', $html, $export));
        preg_match_all('#<input type="hidden" name="parameters\[([A-Za-z]+)\]" value="([^"]*)">#', $export[1] ?? '', $sent);
        $this->assertEquals(['itemId' => $id, 'billedBy' => 'here'], array_combine($sent[1], $sent[2]));
        $this->assertStringContainsString('<input type="hidden" name="list" value="/admin/store/'.$id.'">', $export[1] ?? '');
    }

    /**
     * A saved view of the recurring items' report, the caller's own.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, string>  $parameters  Its parameters.
     * @return array<string, mixed>
     */
    private static function savedView(string $word, string $name, array $parameters): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r84fe720a95b01122194fced796bbc777"', 'reportKey' => 'recurringItemList', 'name' => $name, 'groupBy' => null,
            'parameters' => $parameters, 'sort' => null, 'shared' => false,
            'madeBy' => ['id' => A::id('signedIn'), 'etag' => '"r0d033ce70c1d04f3704a4cd5c94a6cf8"', 'name' => self::ACCOUNT_NAME],
            'yours' => ['mayChange' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }
}
