<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Places\AreaList;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Http\Controllers\Admin\Places\ToolList;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\ListUrl;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A tool's page and an area's, which is its form (docs/design.md ACC-29, ACC-12, ADM-1, D317), with the client
 * faked, beside what its Save sends (PlaceEditScreensTest, AreaRequirementsScreensTest): under the record head,
 * with links to its sections, no Edit, and Stop access here or Allow access again, by the place's own mark,
 * and Delete in More; stepping through the Tools page as it was filtered and through the Areas page, whose rows
 * lead to it carrying the list's address, every address of the page keeping it; More drawn disabled with the
 * kit's sentence without the permissions; and a new tool's and a new area's page, with Back alone, Create and
 * the idempotency key.
 */
final class PlacePageTest extends AdminScreenTestCase
{
    /** Everything a person who runs tools and areas holds. */
    private const array MANAGER = ['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.tool.returnToService', 'access.tool.takeOutOfService',
        'access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.returnToService', 'access.area.takeOutOfService'];

    public function test_a_tools_page_stands_under_the_head_with_its_sections_and_more_by_its_mark_and_no_edit(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/tools/'.A::id('saw'), 200, ['hardware' => [], 'certifications' => []] + PlaceScreensTest::tool('saw', 'Track saw'));

        $page = $this->get('/admin/tools/'.A::id('saw'))->assertOk();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowPlace::HEAD);
        $this->assertStringContainsString('form="'.ShowPlace::FORM_ID.'"', $head, 'Save stands in the head and sends the page\'s form.');
        $this->assertStringContainsString('href="http://localhost/admin/tools" title="Back to Tools" data-testid="back"', $head, 'Opened directly, Back alone leads to the Tools page.');
        $this->assertStringContainsString('data-mh-record-renews', $head);
        $page->assertSeeInOrder(['href="#placeDetailsSection"', 'href="#placeRequiresSection"', 'href="#placeHardwareSection"', 'href="#placeSessionsSection"'], false);
        foreach (['takeOutOfService', 'retirePlace'] as $act) {
            $this->assertStringContainsString('data-testid="'.$act.'"', $head, $act.' stands in More.');
        }
        $this->assertStringNotContainsString('data-testid="returnToService"', $head, 'Allow access again is offered for a mark of its own alone.');
        $this->assertStringNotContainsString('>Edit<', $html, 'There is no Edit.');
        $this->assertStringContainsString('<h2 class="card-title" id="placeDetailsSectionTitle">Details</h2>', $html, 'A section of one card draws one heading.');

        $this->api->respond('GET', '/api/v1/tools/'.A::id('planer'), 200, ['hardware' => [], 'certifications' => [], 'inService' => false, 'outOfServiceReason' => 'Blade', 'outOfServiceSince' => PlaceScreensTest::moment()] + PlaceScreensTest::tool('planer', 'Planer'));
        $marked = InPlace::part((string) $this->get('/admin/tools/'.A::id('planer'))->assertOk()->getContent(), ShowPlace::HEAD);
        $this->assertStringContainsString('data-testid="returnToService"', $marked);
        $this->assertStringNotContainsString('data-testid="takeOutOfService"', $marked);
    }

    public function test_an_areas_page_draws_its_sections_and_the_dialog_of_delete_in_more(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/areas/'.A::id('wood'), 200, ['hardware' => [], 'certifications' => []] + PlaceScreensTest::area('wood', 'Wood shop'));

        $page = $this->get('/admin/areas/'.A::id('wood'))->assertOk();

        $page->assertSeeInOrder(['href="#placeDetailsSection"', 'href="#placeRequiresSection"', 'href="#placeInsideSection"', 'href="#placeHardwareSection"'], false);
        $head = InPlace::part((string) $page->getContent(), ShowPlace::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/areas/'.A::id('wood').'/delete" data-mh-modal="" data-mh-target="'.ShowPlace::WHOLE.'"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/areas/'.A::id('wood').'/out-of-service" data-mh-modal="" data-mh-target="'.ShowPlace::WHOLE.'"', $head);
    }

    public function test_the_tools_rows_lead_to_the_page_which_steps_through_the_list_as_it_was_filtered_and_every_address_keeps_it(): void
    {
        $this->signInHolding([...self::MANAGER, 'access.accessRecord.view']);
        $room = ['id' => A::id('room'), 'etag' => '"rad38e41605690354a151393a0970d92f"', 'name' => 'Wood room'];
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('room', 'Wood room')]));
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('saw', 'Track saw', $room)]));
        $list = '/admin/tools?areaId='.A::id('room').'&inService=yes';

        $rows = $this->get($list)->assertOk();

        $declared = app(ListRegistry::class)->named(ToolList::ROUTE, ToolList::OPERATION);
        $this->assertSame(ToolList::class, $declared->neighbors);
        $kept = ListUrl::FIELD.'='.rawurlencode($list);
        $rows->assertSee('<a href="http://localhost/admin/tools/'.A::id('saw').'?'.$kept.'" data-testid="placeName">Track saw</a>', false);

        $this->api->respond('GET', '/api/v1/tools/'.A::id('saw'), 200, ['hardware' => [], 'certifications' => []] + PlaceScreensTest::tool('saw', 'Track saw', $room));
        $this->api->fallback('GET', '/api/v1/toolSessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/tools/'.A::id('saw').'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('lathe'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Lathe'],
            'next' => ['id' => A::id('planer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Planer'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $page = 'http://localhost/admin/tools/'.A::id('saw');

        $html = (string) $this->get($page.'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, ShowPlace::HEAD);
        $this->assertStringContainsString('href="'.url('/admin/tools/'.A::id('lathe')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/tools/'.A::id('planer')).'?'.$kept.'" rel="next"', $head);
        $this->assertSame(['areaId' => A::id('room'), 'inService' => 'true'], $this->api->callsTo('GET', '/api/v1/tools/'.A::id('saw').'/neighbors')[0]['query'], 'The neighbors are read with the list\'s filters.');
        $this->assertStringContainsString('action="'.$page.'?'.$kept.'"', $html, 'The form keeps where the page was opened from.');
        foreach (['/out-of-service', ''] as $act) {
            $this->assertStringContainsString($page.$act.'?'.$kept, $head, 'So does each act in More.');
        }
        $this->assertStringContainsString('/requirements/new?'.$kept, $html, 'So does the certifications\' Add.');
    }

    public function test_the_areas_rows_lead_to_the_page_which_steps_through_the_list_with_its_filter_of_the_retired_alone(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/areas');

        $rows = $this->get('/admin/areas')->assertOk();

        $this->assertSame(['listAreas', AreaList::class, [ListFilter::RETIRED]], [app(ListRegistry::class)->named(AreaList::ROUTE, AreaList::OPERATION)->operation, app(ListRegistry::class)->named(AreaList::ROUTE, AreaList::OPERATION)->neighbors, app(ListRegistry::class)->named(AreaList::ROUTE, AreaList::OPERATION)->filterFields()]);
        $rows->assertSee('<a href="http://localhost/admin/areas/'.A::id('wood').'?'.$kept.'" data-testid="placeName">Wood shop</a>', false);

        $this->api->respond('GET', '/api/v1/areas/'.A::id('wood'), 200, ['hardware' => [], 'certifications' => []] + PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'));
        $this->api->respond('GET', '/api/v1/areas/'.A::id('wood').'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('main'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Main building'],
            'next' => null, 'place' => 2, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $head = InPlace::part((string) $this->get('/admin/areas/'.A::id('wood').'?'.$kept)->assertOk()->getContent(), ShowPlace::HEAD);

        $this->assertStringContainsString('href="'.url('/admin/areas/'.A::id('main')).'?'.$kept.'" rel="prev"', $head);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas/'.A::id('wood').'/neighbors')[0]['query'], 'The list draws no filter, so none is sent.');
    }

    public function test_without_the_permissions_save_and_each_act_in_more_are_drawn_disabled(): void
    {
        $this->signInHolding(['access.tool.view']);
        $this->api->respond('GET', '/api/v1/tools/'.A::id('saw'), 200, ['hardware' => [], 'certifications' => []] + PlaceScreensTest::tool('saw', 'Track saw'));

        $page = $this->get('/admin/tools/'.A::id('saw'))->assertOk();

        foreach (['save', 'takeOutOfService', 'retirePlace'] as $control) {
            self::assertControlDisabled($page, $control);
        }
        $page->assertSee('data-testid="placeAreaWords"', false);
    }

    public function test_a_new_tools_page_and_a_new_areas_have_back_alone_create_and_the_idempotency_key(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        foreach (['tools' => 'Tools', 'areas' => 'Areas'] as $plural => $words) {
            $page = $this->get('/admin/'.$plural.'/new')->assertOk();

            self::assertAdminPage($page);
            $html = (string) $page->getContent();
            $head = InPlace::part($html, ShowPlace::HEAD);
            $this->assertStringContainsString('href="http://localhost/admin/'.$plural.'" title="Back to '.$words.'" data-testid="back"', $head);
            $this->assertStringContainsString('>Create</button>', $head);
            $this->assertStringNotContainsString('data-testid="more"', $head);
            $this->assertStringNotContainsString('data-testid="discard"', $head);
            $this->assertStringContainsString('data-testid="sectionLinks"', $head, 'Its head links to its sections.');
            $this->assertStringContainsString('action="http://localhost/admin/'.$plural.'" data-mh-page', $html);
            $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[^"]{16,}"#', $html);
            $this->assertStringContainsString('id="placeAccessSection"', $html, 'A new one asks its Access.');
            $this->assertStringContainsString('id="placeRequiresSection"', $html, 'And the certifications it requires.');
        }
    }
}
