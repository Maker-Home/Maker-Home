<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use Illuminate\Support\Facades\Blade;

/**
 * The list's bar over a list of one record's, whose route takes the record's id (docs/design.md ADM-1):
 * every address the bar builds carries the route's parameters, the form's action, a pill's Remove filter,
 * Clear all and each built-in view, and so do the mended address and the address as kept.
 */
final class ListBarRouteParametersTest extends AdminTestCase
{
    /** The record's id the route takes. */
    private const string CODE = 'Kq7mZx2Nv8Rt4Lp6Wd3Hs9Jb';

    public function test_every_address_the_bar_builds_carries_the_routes_parameters(): void
    {
        $this->holding(PermissionKey::MoneyDiscountCodeView);
        $list = new ListDeclaration('admin.discountCodes.claims', 'listDiscountCodeClaims', filters: [
            ListFilter::choice('state', 'Status', ['counts' => 'Counts', 'released' => 'Released'])->shownFromStart(),
            ListFilter::text('orderReference', 'Order'),
        ], views: [new BuiltInView('Released', ['state' => 'released'])], routeParameters: ['discountCodeId']);
        $code = ['discountCodeId' => self::CODE];
        $at = 'http://localhost/admin/discountCodes/'.self::CODE.'/claims';
        $bars = app(ListBars::class);
        $query = ListReader::read($list, ['state' => 'counts', 'orderReference' => 'ORDER-1']);

        $html = Blade::render('<x-list-bar :bar="$bar" label="Claims" />', ['bar' => $bars->bar($list, $query, null, $code)]);

        $this->assertStringContainsString('<form method="get" action="'.$at.'"', $html);
        $this->assertStringContainsString('href="'.$at.'?state=counts" data-mh-bar-remove>Remove filter</a>', $html);
        $this->assertStringContainsString('href="'.$at.'" data-testid="clearAll"', $html);
        $this->assertStringContainsString('<a class="mh-bar__choice" href="'.$at.'?state=released&amp;view=built-in-released" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn" >Released<span class="mh-bar__builtIn" title="Built-in view.', $html);
        $this->assertSame($at.'?state=counts&orderReference=ORDER-1', $bars->mended($list, ['state' => 'counts', 'orderReference' => 'ORDER-1', 'bogus' => '1'], $query, null, $code));
        $this->assertNull($bars->mended($list, ['state' => 'counts', 'orderReference' => 'ORDER-1'], $query, null, $code));
        $this->assertSame($at.'?state=counts&orderReference=ORDER-1', $bars->address($list, $query, null, $code));
    }
}
