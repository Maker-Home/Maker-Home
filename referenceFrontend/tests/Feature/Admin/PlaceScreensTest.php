<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The pages of tools and areas, and giving a role limited to an area (docs/design.md
 * ACC-29, ACC-12, HW-5, D126, D284, D285), with the client faked: the Tools page with each tool's area and
 * status in plain words; a tool's page with its Hardware card and New hardware here; the Areas page drawn
 * as the tree, with each area's address, stewards and status and the lines for what is taken from above;
 * an area's page with what is inside it; the forms that add, edit and take out of service, each sending
 * what the operation takes; Return to service for a mark of the place's own alone, and Retire; the Shops
 * page gone; and Reaches on giving a role. A viewer is
 * drawn every change disabled, and each page drawn with its view permission alone leaves out no control.
 */
final class PlaceScreensTest extends AdminScreenTestCase
{
    /** The version tag every place and piece of hardware here is answered with, which its forms send back. */
    private const string TAG = '"rd36b7b3110816836da70cca8c8386b79"';

    public function test_the_tools_page_names_each_tools_area_and_status_and_offers_what_the_person_may_do(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([
            self::tool('laser', 'Laser engraver', area: ['id' => A::id('room'), 'etag' => '"rad38e41605690354a151393a0970d92f"', 'name' => 'Wood room']),
            ['inService' => false, 'outOfServiceReason' => 'Blade being replaced', 'outOfServiceSince' => self::moment()] + self::tool('saw', 'Track saw'),
            ['inService' => false, 'outOfServiceReason' => 'Dust collector off', 'outOfServiceSince' => self::moment(), 'outOfServiceInheritedFrom' => ['id' => A::id('wood'), 'etag' => '"r1825b69abd6c32e96d5fe87cd2786a82"', 'name' => 'Wood shop']] + self::tool('planer', 'Planer'),
            ['retiredAt' => self::moment()] + self::tool('old', 'Old drill'),
        ]));

        $page = $this->get('/admin/tools');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Tools');
        $page->assertSee('A tool is a machine that access is controlled to, such as a laser cutter.');
        $page->assertSeeInOrder(['Name', 'Area', 'Status']);
        $page->assertSeeInOrder(['Laser engraver', 'Wood room', 'In service', 'Stop access here', 'Delete']);
        $page->assertSee('<a href="http://localhost/admin/tools/'.A::id('laser').'?from=%2Fadmin%2Ftools" data-testid="placeName">Laser engraver</a>', false);
        $page->assertSeeInOrder(['Track saw', 'None', 'Access stopped', 'Blade being replaced', 'Since', 'Allow access again']);
        $page->assertSeeInOrder(['Planer', 'Access stopped', 'at Wood shop', 'Dust collector off', 'Stop access here']);
        $page->assertSeeInOrder(['Old drill', 'Deleted']);
        $page->assertSee('href="http://localhost/admin/tools/new" data-testid="addPlace"', false)->assertSee('New tool');
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="retirePlace"'), 'A retired tool is offered nothing.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="returnToService"'), 'Return to service is offered for a mark of the tool\'s own alone.');
    }

    public function test_a_viewer_is_drawn_every_change_disabled_and_the_shops_page_is_gone(): void
    {
        $this->signInHolding(['access.tool.view', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser engraver')]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building')]));

        $tools = $this->get('/admin/tools');
        $areas = $this->get('/admin/areas');

        foreach (['addPlace', 'takeOutOfService', 'retirePlace'] as $testid) {
            self::assertDrawnDisabled($tools, $testid);
        }
        foreach (['addPlace', 'takeOutOfService'] as $testid) {
            self::assertDrawnDisabled($areas, $testid);
        }
        $tools->assertDontSee('href="http://localhost/admin/tools/new"', false);
        self::assertMenuOffers($areas, 'Areas');
        $areas->assertDontSee('<span class="nav-link-title">Shops</span>', false);
        $areas->assertDontSee('Stewards')->assertDontSee('data-testid="placeStewards"', false);
        $this->get('/admin/shops')->assertNotFound();
        $this->get('/admin/shops/new')->assertNotFound();
    }

    public function test_the_areas_page_draws_the_tree_with_each_areas_address_stewards_and_status(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService', 'system.role.view']);
        $address = ['lines' => ['1 Main Street'], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00001', 'country' => 'US'];
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([
            self::area('room', 'Wood room', parent: 'wood', address: ['lines' => ['2 Back Lane'], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00001', 'country' => 'US'], markFrom: ['id' => A::id('wood'), 'etag' => '"r1825b69abd6c32e96d5fe87cd2786a82"', 'name' => 'Wood shop']),
            ['inService' => false, 'outOfServiceReason' => 'Dust collector off', 'outOfServiceSince' => self::moment()] + self::area('wood', 'Wood shop', parent: 'main', address: $address, addressFrom: ['id' => A::id('main'), 'etag' => '"reb265f673158133517c66a9bc393b3bf"', 'name' => 'Main building']),
            self::area('main', 'Main building', address: $address),
            self::area('class', 'Classroom', parent: 'main', address: $address, addressFrom: ['id' => A::id('main'), 'etag' => '"reb265f673158133517c66a9bc393b3bf"', 'name' => 'Main building']),
            self::area('shed', 'Shed'),
        ]));
        $this->api->respond('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([
            ['etag' => '"r1c1fcee11929c9928e3f0cfd69804305"', 'person' => A::personSummary('sam', 'Sam Steward'), 'roles' => [A::roleSummary('steward', 'Shop steward')], 'certifications' => [], 'limitedTo' => [['type' => 'area', 'recordId' => A::id('wood')]]],
            ['etag' => '"r6aad85f178c74ece10fb0f94b1ceea3e"', 'person' => A::personSummary('ada', 'Ada Admin'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $page = $this->get('/admin/areas');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Areas');
        $page->assertSee('An area is a place that access is controlled to: a site, a building, a shop or a room.');
        $page->assertSeeInOrder(['Name', 'Address', 'Stewards', 'Status']);
        $page->assertSeeInOrder(['Main building', '1 Main Street, Springfield, State 00001, US', 'None. A system admin looks after it.', 'In service',
            'Classroom', 'None. A system admin looks after it.',
            'Wood shop', 'Sam Steward', 'Access stopped', 'Dust collector off', 'Allow access again',
            'Wood room', '2 Back Lane, Springfield, State 00001, US', 'Sam Steward', 'From Wood shop', 'Access stopped', 'at Wood shop', 'Dust collector off', 'Stop access here',
            'Shed', 'None', 'None. A system admin looks after it.']);
        $this->assertSame(1, substr_count((string) $page->getContent(), '1 Main Street'), 'An area that takes the address of the area it is inside does not repeat it.');
        $page->assertDontSee('From Main building')->assertDontSee('data-testid="noStewards"', false);
        $this->assertSame([0, 1, 1, 2, 0], array_map('intval', self::depths((string) $page->getContent())), 'Each area is drawn under the area it is inside, by name.');
        $page->assertSee('class="mh-inside-2"', false)->assertDontSee('Ada Admin');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="returnToService"'), 'Return to service is offered for a mark of the area\'s own alone.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/shops'));
    }

    public function test_the_areas_page_with_no_steward_anywhere_draws_one_line_in_place_of_the_stewards_column(): void
    {
        $this->signInHolding(['access.area.view', 'system.role.view']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building'), self::area('wood', 'Wood shop', parent: 'main')]));
        $this->api->respond('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([
            ['etag' => '"r6aad85f178c74ece10fb0f94b1ceea3e"', 'person' => A::personSummary('ada', 'Ada Admin'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $page = $this->get('/admin/areas')->assertOk();

        $page->assertSee('data-testid="noStewards"', false)->assertSeeText('No stewards yet. A system admin looks after every area.');
        $page->assertDontSee('data-testid="placeStewards"', false)->assertDontSeeText('Stewards:')->assertDontSeeText('None. A system admin looks after it.');
    }

    public function test_the_areas_page_offers_retired_from_the_start_and_asks_the_retired_ones_alone_where_it_is_set(): void
    {
        $this->signInHolding(['access.area.view']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building')]));

        $page = $this->get('/admin/areas');

        $page->assertSee('data-testid="listBar"', false)->assertSeeInOrder(['Deleted', 'Main building']);
        $page->assertSee('built-in-deleted', false);
        $this->assertArrayNotHasKey('retired', $this->api->callsTo('GET', '/api/v1/areas')[0]['query'], 'Left out, the list asks the areas not retired, as the API gives them.');

        $this->api->respondTo('GET', '/api/v1/areas', ['retired' => 'true', 'limit' => '200'], 200, A::list([]));
        $retired = $this->get('/admin/areas?retired=yes');

        $retired->assertOk()->assertSee('No deleted areas.');
        $this->assertSame('true', array_last($this->api->callsTo('GET', '/api/v1/areas'))['query']['retired'] ?? null, 'Set, the list asks the retired ones alone.');
    }

    public function test_an_areas_page_names_what_it_is_inside_its_address_stewards_and_what_is_inside_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService', 'system.role.view']);
        $id = A::id('wood');
        $wood = ['inService' => false, 'outOfServiceReason' => 'Power cut', 'outOfServiceSince' => self::moment(), 'outOfServiceInheritedFrom' => ['id' => A::id('main'), 'etag' => '"reb265f673158133517c66a9bc393b3bf"', 'name' => 'Main building'], 'hardware' => []] + self::area('wood', 'Wood shop', parent: 'main');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, $wood);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building'), self::area('wood', 'Wood shop', parent: 'main'), self::area('room', 'Wood room', parent: 'wood'), self::area('bench', 'Bench', parent: 'room')]));
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([self::tool('saw', 'Track saw', area: ['id' => $id, 'etag' => '"r780ca3c4b272090fed6272e0296af927"', 'name' => 'Wood shop']), self::tool('planer', 'Planer', area: ['id' => A::id('room'), 'etag' => '"rad38e41605690354a151393a0970d92f"', 'name' => 'Wood room'])]));
        $this->api->respond('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([
            ['etag' => '"r1c1fcee11929c9928e3f0cfd69804305"', 'person' => A::personSummary('sam', 'Sam Steward'), 'roles' => [A::roleSummary('steward', 'Shop steward')], 'certifications' => [], 'limitedTo' => [['type' => 'area', 'recordId' => A::id('main')]]],
        ]));

        $this->answerNoStewardRoles();

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Wood shop', 'Access stopped', 'Inside', 'Main', 'Details', 'Status', 'Access stopped', 'at Main building', 'Power cut', 'Name', 'Inside', 'Address']);
        $page->assertSeeInOrder(['Areas inside', 'Wood room', 'Tools', 'Track saw', 'Hardware', 'No hardware is located here yet.', 'Stewards', 'Sam Steward', 'From Main building']);
        $page->assertDontSee('Bench')->assertDontSee('Planer');
        $page->assertDontSee('data-testid="returnToService"', false)->assertSee('data-testid="takeOutOfService"', false);
        $this->assertSame($id, $this->api->callsTo('GET', '/api/v1/tools')[0]['query']['areaId']);
    }

    public function test_an_areas_stewards_are_the_roles_held_limited_to_it_each_with_remove_and_what_the_role_lets_them_do_there(): void
    {
        $this->signInHolding(['access.area.view', 'system.role.view', 'system.globalAdmin', 'members.personList.view']);
        $id = A::id('wood');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::area('wood', 'Wood shop'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('wood', 'Wood shop')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([
            ['limit' => ['type' => 'area', 'recordId' => $id]] + A::roleGrant('holding', 'sam', 'Sam Steward', 'steward', 'Shop steward'),
            ['limit' => ['type' => 'area', 'recordId' => A::id('metal')]] + A::roleGrant('elsewhere', 'max', 'Max Metal', 'steward', 'Shop steward'),
            A::roleGrant('everywhere', 'ada', 'Ada Admin', 'admin', 'System admin'),
        ]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward', ['access.area.edit', 'access.tool.edit', 'members.person.view']), A::role('treasurer', 'Treasurer', ['money.invoice.view'])]));
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $card = InPlace::part((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent(), ShowPlace::STEWARDS);

        $this->assertStringContainsString('Sam Steward', $card);
        $this->assertStringNotContainsString('Max Metal', $card, 'A holding limited to another area is not this one\'s.');
        $this->assertStringNotContainsString('Ada Admin', $card, 'A holding with no limit is no steward of the area.');
        $this->assertStringContainsString('action="http://localhost/admin/areas/'.$id.'/stewards/'.A::id('sam').'/'.A::id('holding').'"', $card);
        $this->assertStringContainsString('href="http://localhost/admin/areas/'.$id.'/stewards/new" data-mh-modal="" data-mh-target="placeStewards"', $card);
        $this->assertMatchesRegularExpression('#What Shop steward lets a steward do here and in every area inside it: Access [0-9]+ of [0-9]+\.#', $card, 'The role is worded as the Roles page words it, over what a holding limited to an area carries.');
        $this->assertStringNotContainsString('Members', $card, 'What the role holds that an area cannot limit is not said.');
    }

    public function test_add_steward_and_remove_are_drawn_disabled_for_a_person_who_may_see_the_roles_but_not_give_them(): void
    {
        $this->signInHolding(['access.area.view', 'system.role.view']);
        $id = A::id('wood');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::area('wood', 'Wood shop'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('wood', 'Wood shop')]));
        $this->api->respond('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([['limit' => ['type' => 'area', 'recordId' => $id]] + A::roleGrant('holding', 'sam', 'Sam Steward', 'steward', 'Shop steward')]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward', ['access.area.edit'])]));
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/areas/'.$id)->assertOk();

        self::assertDrawnDisabled($page, 'addSteward');
        self::assertDrawnDisabled($page, 'removeSteward');
    }

    public function test_the_form_add_steward_offers_the_roles_an_area_can_limit_and_with_script_off_finds_people_each_with_add(): void
    {
        $this->signInHolding(['access.area.view', 'system.role.view', 'system.globalAdmin', 'members.personList.view']);
        $id = A::id('wood');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::area('wood', 'Wood shop'));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward', ['access.area.edit']), A::role('treasurer', 'Treasurer', ['money.invoice.view'])]));
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('sam', 'Sam Steward')]));

        $html = (string) $this->get('/admin/areas/'.$id.'/stewards/new?search=Sam&roleId='.A::id('steward'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<option value="'.A::id('steward').'" selected(="selected")?>Shop steward: Access [0-9]+ of [0-9]+</option>#', $html);
        $this->assertStringNotContainsString('Treasurer', $html, 'A role that holds nothing an area can limit is not offered.');
        $this->assertStringContainsString('limited to Wood shop and every area inside it', $html);
        $this->assertMatchesRegularExpression('#name="pickedPersonId" value="'.A::id('sam').'"#', $html);
        $this->assertSame('Sam', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search'] ?? null);
    }

    public function test_add_steward_gives_the_role_chosen_limited_to_the_area_and_redraws_the_card(): void
    {
        $this->signInHolding(['access.area.view', 'system.role.view', 'system.globalAdmin', 'members.personList.view']);
        $id = A::id('wood');
        $this->api->respond('POST', '/api/v1/people/'.A::id('sam').'/roleGrants', 201, ['limit' => ['type' => 'area', 'recordId' => $id]] + A::roleGrant('holding', 'sam', 'Sam Steward', 'steward', 'Shop steward'));

        $this->call('POST', '/admin/areas/'.$id.'/stewards', ['personId' => A::id('sam'), 'roleId' => A::id('steward')], [], [], InPlace::pressed(ShowPlace::STEWARDS, 'http://localhost/admin/areas/'.$id))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/areas/'.$id);

        $this->assertSame(['roleId' => A::id('steward'), 'limit' => ['type' => 'area', 'recordId' => $id]], $this->api->callsTo('POST', '/api/v1/people/'.A::id('sam').'/roleGrants')[0]['body']);
    }

    /**
     * Answer an area's page's reads of the holdings of roles, the roles and the catalogue, with no steward.
     */
    private function answerNoStewardRoles(): void
    {
        $this->api->fallback('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
    }

    public function test_a_tools_page_shows_its_hardware_and_offers_add_hardware_here(): void
    {
        $this->signInHolding(['access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.delete', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['hardware' => [self::piece('front', 'Laser reader')], 'inService' => false, 'outOfServiceReason' => 'Lens cracked', 'outOfServiceSince' => self::moment()] + self::tool('laser', 'Laser engraver'));

        $page = $this->get('/admin/tools/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Laser engraver', 'Status', 'Access stopped', 'Lens cracked', 'Every scan here is refused until access is allowed again.', 'Area', 'None']);
        $page->assertSeeInOrder(['Hardware', 'Name', 'Type', 'Status', 'Laser reader', 'Reader', 'Online']);
        $page->assertSee('href="http://localhost/admin/hardware/new?location=tool%3A'.$id.'"', false)->assertSee('New hardware here');
        $page->assertSee('data-testid="returnToService"', false)->assertDontSee('Areas inside');
        self::assertDrawnDisabled($page, 'save');
        $page->assertSee('<a href="http://localhost/admin/hardware/'.A::id('front').'" data-testid="hardwareHereName">Laser reader</a>', false);
    }

    public function test_a_tools_page_left_without_hardware_says_so_and_draws_add_hardware_here_disabled(): void
    {
        $this->signInHolding(['access.tool.view']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser engraver'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSee('You may not see the hardware here.')->assertDontSee('href="http://localhost/admin/hardware/new', false);
        self::assertDrawnDisabled($page, 'addHardwareHere');
    }

    public function test_a_deleted_tool_offers_nothing_to_change(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.delete']);
        $id = A::id('old');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['retiredAt' => self::moment(), 'hardware' => []] + self::tool('old', 'Old drill'));

        $page = $this->get('/admin/tools/'.$id);

        foreach (['takeOutOfService', 'addHardwareHere'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
    }

    public function test_the_pages_of_tools_and_areas_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $tool = ['hardware' => [], 'certifications' => [['certification' => ['id' => A::id('cert'), 'etag' => '"ra322dfb8d2fbc8bf3239903efd153e92"', 'name' => 'Laser engraver'], 'required' => true, 'area' => null]]] + self::tool('laser', 'Laser engraver');
        $areas = A::list([self::area('main', 'Main building'), self::area('wood', 'Wood shop', parent: 'main')]);
        $script = function () use ($tool, $areas): void {
            $this->api->fallback('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser engraver')]));
            $this->api->fallback('GET', '/api/v1/tools/'.A::id('laser'), 200, $tool);
            $this->api->fallback('GET', '/api/v1/areas', 200, $areas);
            $this->api->fallback('GET', '/api/v1/areas/'.A::id('wood'), 200, ['hardware' => []] + self::area('wood', 'Wood shop', parent: 'main'));
            $this->api->fallback('GET', '/api/v1/permissions/access.area.edit/holders', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/toolSessions', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/roleGrants', 200, A::list([['limit' => ['type' => 'area', 'recordId' => A::id('wood')]] + A::roleGrant('holding', 'sam', 'Sam Steward', 'steward', 'Shop steward')]));
            $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward', ['access.area.edit', 'access.tool.edit'])]));
            $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        };

        $this->assertControlsDisabledNotLeftOut('/admin/tools', [PermissionKey::AccessToolView], $script);
        $this->assertControlsDisabledNotLeftOut('/admin/areas', [PermissionKey::AccessAreaView], $script);
        $this->assertControlsDisabledNotLeftOut('/admin/tools/'.A::id('laser'), [PermissionKey::AccessToolView], $script, ['discard', 'discardItem']);
        // The stewards are holdings of roles, a record a person who may not see the roles is not drawn (SEC-10).
        $this->assertControlsDisabledNotLeftOut('/admin/areas/'.A::id('wood'), [PermissionKey::AccessAreaView], $script, ['discard', 'discardItem', 'addSteward', 'removeSteward']);
    }

    public function test_adding_a_tool_sends_its_name_and_area_and_editing_sends_none_for_none(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('room', 'Wood room', parent: 'wood'), self::area('wood', 'Wood shop'), ['retiredAt' => self::moment()] + self::area('old', 'Old shop')]));

        $form = $this->get('/admin/tools/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['New tool', 'Create', 'Name', 'Area', 'None', 'Wood shop', 'Wood room', 'That area\'s steward looks after it. With none, only a system admin does.'])->assertDontSee('Old shop')->assertDontSee('Shop<', false);
        $form->assertSee("\u{00A0}\u{00A0}\u{00A0}Wood room", false)->assertSee('name="idempotencyKey"', false);
        $this->api->respond('POST', '/api/v1/tools', 201, self::tool('laser', 'Laser engraver'));
        $this->post('/admin/tools', ['name' => 'Laser engraver', 'areaId' => A::id('room'), 'sessionMode' => 'onAndOff', 'sessionMinutes' => '240', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/tools/'.A::id('laser'));
        $this->assertSame(['name' => 'Laser engraver', 'areaId' => A::id('room'), 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400], $this->api->callsTo('POST', '/api/v1/tools')[0]['body']);

        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser engraver'));
        $this->get('/admin/tools/'.$id)->assertSee('value="Laser engraver"', false)->assertDontSee('Edit a tool');
        $this->get('/admin/tools/'.$id.'/edit')->assertNotFound();
        $this->api->respond('PATCH', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser 2'));
        $this->patch('/admin/tools/'.$id, ['name' => 'Laser 2', 'areaId' => '', 'sessionMode' => 'onAndOff', 'sessionMinutes' => '240', 'etag' => self::TAG])->assertRedirect('/admin/tools/'.$id);
        $this->assertSame(['name' => 'Laser 2', 'areaId' => null, 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400], $this->api->callsTo('PATCH', '/api/v1/tools/'.$id)[0]['body']);
    }

    public function test_a_refused_tool_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/tools', 403, A::refusal('permissionMissing', 'Choose your own area for this tool.', permission: 'access.tool.create'));

        $this->assertBackWithRefusal($this->from('/admin/tools/new')->post('/admin/tools', ['name' => 'Saw', 'areaId' => '', 'sessionMode' => 'onAndOff', 'sessionMinutes' => '240', 'idempotencyKey' => str_repeat('b', 32)]), '/admin/tools/new', 'Choose your own area for this tool.');
    }

    public function test_the_area_form_offers_inside_as_the_tree_and_its_address_and_sends_what_changed(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building'), self::area('wood', 'Wood shop', parent: 'main'), self::area('room', 'Wood room', parent: 'wood'), self::area('class', 'Classroom', parent: 'main')]));

        $new = $this->get('/admin/areas/new');

        self::assertAdminPage($new);
        $new->assertSeeInOrder(['New area', 'Create', 'Name', 'Inside', 'Nothing: a building or a site', 'Main building', 'Classroom', 'Wood shop', 'Wood room', 'That area\'s steward looks after this one too.']);
        $new->assertSeeInOrder(['Address', 'Leave empty to use the address of the area it is inside.', 'Address line 1', 'Address line 2', 'Address line 3', 'City', 'State or region', 'Postal code', 'Country']);
        $this->api->respond('POST', '/api/v1/areas', 201, self::area('bench', 'Bench', parent: 'room'));
        $this->post('/admin/areas', ['name' => 'Bench', 'areaId' => A::id('room'), 'drawnAreaId' => '', 'address' => ['lines' => ['', '', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''], 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('/admin/areas/'.A::id('bench'));
        $this->assertSame(['name' => 'Bench', 'parentId' => A::id('room'), 'address' => null], $this->api->callsTo('POST', '/api/v1/areas')[0]['body']);

        $id = A::id('wood');
        $address = ['lines' => ['2 Side Street'], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00002', 'country' => 'US'];
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, self::area('wood', 'Wood shop', parent: 'main', address: $address));
        $edit = $this->get('/admin/areas/'.$id);
        $edit->assertSee('value="'.A::id('main').'" selected', false)->assertSee('value="2 Side Street"', false)->assertSee('name="drawnAreaId" value="'.A::id('main').'"', false);
        $edit->assertDontSee('value="'.A::id('room').'"', false)->assertDontSee('<option value="'.$id.'"', false)->assertSee('Classroom');
        $this->api->respond('PATCH', '/api/v1/areas/'.$id, 200, self::area('wood', 'Woodworking', parent: 'main'));
        $this->patch('/admin/areas/'.$id, ['name' => 'Woodworking', 'areaId' => A::id('main'), 'drawnAreaId' => A::id('main'), 'address' => ['lines' => ['2 Side Street', ''], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00002', 'country' => 'US'], 'etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['name' => 'Woodworking', 'address' => $address], $this->api->callsTo('PATCH', '/api/v1/areas/'.$id)[0]['body'], 'Inside is sent only where it changed.');
        $this->api->respond('PATCH', '/api/v1/areas/'.$id, 200, self::area('wood', 'Woodworking'));
        $this->patch('/admin/areas/'.$id, ['name' => 'Woodworking', 'areaId' => '', 'drawnAreaId' => A::id('main'), 'etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['name' => 'Woodworking', 'parentId' => null, 'address' => null], $this->api->callsTo('PATCH', '/api/v1/areas/'.$id)[1]['body']);
    }

    public function test_a_new_area_asks_its_access_and_certifications_and_create_sets_each_once_made(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.edit', 'certifications.certification.view', 'messages.document.view']);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $html = (string) $this->get('/admin/areas/new')->assertOk()->getContent();
        foreach (['areaRequirementsField', 'placeAgeLinesGroup', 'placeHoursGroup', 'newPlaceCertifications', 'newPlaceRequiredCertifications'] as $group) {
            $this->assertStringContainsString('data-testid="'.$group.'"', $html, $group.' is asked on the new area\'s page.');
        }
        $this->assertStringContainsString('name="drawnAgeLines" value="0:alone 16:alone 18:alone"', $html, 'Each band starts as a place given no line reads.');
        $this->assertSame(1, preg_match('#name="drawnHours" value="([^"]*)"#', $html, $hours));
        $this->assertStringNotContainsString('data-testid="placeAgeLinesNoPermission"', $html);

        $this->api->respond('POST', '/api/v1/areas', 201, self::area('bench', 'Bench'));
        $this->api->respond('PUT', '/api/v1/areas/'.A::id('bench').'/ageLines', 200, ['etag' => '"r11111111111111111111111111111111"'] + self::area('bench', 'Bench'));
        $this->api->respond('PUT', '/api/v1/areas/'.A::id('bench').'/hours', 200, ['etag' => '"r22222222222222222222222222222222"'] + self::area('bench', 'Bench'));
        $this->api->respond('PUT', '/api/v1/areas/'.A::id('bench').'/requirements', 200, self::area('bench', 'Bench'));
        $this->post('/admin/areas', ['name' => 'Bench', 'areaId' => '', 'drawnAreaId' => '', 'idempotencyKey' => str_repeat('c', 32),
            'drawnAgeLines' => '0:alone 16:alone 18:alone', 'ageLines' => [0 => ['line' => 'notAtAll'], 16 => ['line' => 'withGuardian'], 18 => ['line' => 'alone']],
            'drawnHours' => html_entity_decode($hours[1] ?? ''), 'hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '17:00']],
            'drawnRequirements' => '[]', 'certificationIds' => [A::id('saw')], 'requiredCertificationIds' => [A::id('safety')]])
            ->assertRedirect('/admin/areas/'.A::id('bench'));

        $made = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame(['POST /api/v1/areas', 'PUT /api/v1/areas/'.A::id('bench').'/ageLines', 'PUT /api/v1/areas/'.A::id('bench').'/hours', 'PUT /api/v1/areas/'.A::id('bench').'/requirements'], $made);
        $this->assertSame([['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']], $this->api->callsTo('PUT', '/api/v1/areas/'.A::id('bench').'/ageLines')[0]['body']['ageLines'] ?? null);
        $this->assertSame('"r22222222222222222222222222222222"', $this->api->callsTo('PUT', '/api/v1/areas/'.A::id('bench').'/requirements')[0]['headers']['If-Match'] ?? null, 'Each with the tag the call before answered.');
        $this->assertSame([['certificationId' => A::id('saw'), 'required' => false], ['certificationId' => A::id('safety'), 'required' => true]], $this->api->callsTo('PUT', '/api/v1/areas/'.A::id('bench').'/requirements')[0]['body']['certifications'] ?? null);
    }

    public function test_a_new_areas_age_rules_ask_to_confirm_it_is_you_and_the_answer_sends_the_create_again_under_its_key(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.edit']);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/areas', 201, self::area('bench', 'Bench'));
        $this->api->respond('POST', '/api/v1/areas', 201, self::area('bench', 'Bench'));

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.A::id('bench').'/ageLines', 200, self::area('bench', 'Bench'), '/admin/areas/new', 'POST', '/admin/areas',
            ['name' => 'Bench', 'areaId' => '', 'drawnAreaId' => '', 'idempotencyKey' => str_repeat('c', 32), 'drawnAgeLines' => '0:alone 16:alone 18:alone', 'ageLines' => [0 => ['line' => 'notAtAll'], 16 => ['line' => 'alone'], 18 => ['line' => 'alone']]],
            'setAreaAgeLines', ['areaId' => A::id('bench')])
            ->assertRedirect('/admin/areas/'.A::id('bench'));

        $this->assertSame([str_repeat('c', 32), str_repeat('c', 32)], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/areas')), 'The create is sent again under its key.');
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/areas/'.A::id('bench').'/ageLines'));
    }

    public function test_a_new_tool_sets_the_certifications_it_requires_once_made(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.edit', 'access.area.view', 'certifications.certification.view']);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->get('/admin/tools/new')->assertOk()->assertSee('data-testid="newPlaceCertifications"', false)->assertDontSee('data-testid="newPlaceRequiredCertifications"', false);

        $this->api->respond('POST', '/api/v1/tools', 201, self::tool('laser', 'Laser engraver'));
        $this->api->respond('PUT', '/api/v1/tools/'.A::id('laser').'/requirements', 200, self::tool('laser', 'Laser engraver'));
        $this->post('/admin/tools', ['name' => 'Laser engraver', 'areaId' => '', 'sessionMode' => 'onAndOff', 'sessionMinutes' => '240', 'idempotencyKey' => str_repeat('a', 32),
            'drawnAgeLines' => '0:alone 16:alone 18:alone', 'ageLines' => [0 => ['line' => 'alone'], 16 => ['line' => 'alone'], 18 => ['line' => 'alone']], 'certificationIds' => [A::id('laserCert')]])
            ->assertRedirect('/admin/tools/'.A::id('laser'));

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/tools/'.A::id('laser').'/ageLines'), 'Age rules left as drawn are not sent.');
        $this->assertSame([['certificationIds' => [A::id('laserCert')]]], array_column($this->api->callsTo('PUT', '/api/v1/tools/'.A::id('laser').'/requirements'), 'body'));
    }

    public function test_an_area_the_tree_refuses_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building')]));
        $this->api->respond('POST', '/api/v1/areas', 422, A::refusal('parentNotAllowed', 'This area cannot go inside that one. Choose an area that is not inside it, with fewer levels above it.', ['parentId' => 'Choose another area.']));

        $answer = $this->from('/admin/areas/new')->post('/admin/areas', ['name' => 'Cupboard', 'areaId' => A::id('main'), 'drawnAreaId' => '', 'idempotencyKey' => str_repeat('e', 32)]);

        $this->assertBackWithRefusal($answer, '/admin/areas/new', 'This area cannot go inside that one.');
    }

    public function test_taking_an_area_out_of_service_sends_the_reason_and_returning_it_sends_nothing(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $id = A::id('door');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, self::area('door', 'Main building'));

        $form = $this->get('/admin/areas/'.$id.'/out-of-service');

        self::assertAdminPage($form);
        $form->assertSee('Stop access at Main building')->assertSee('Every scan here is refused until access is allowed again. A reader here shows the reason.')->assertSee('Reason');
        $this->api->respond('POST', '/api/v1/areas/'.$id.'/takeOutOfService', 200, ['inService' => false, 'outOfServiceReason' => 'Lock broken', 'outOfServiceSince' => self::moment()] + self::area('door', 'Main building'));
        $this->put('/admin/areas/'.$id.'/out-of-service', ['reason' => 'Lock broken', 'etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['reason' => 'Lock broken'], $this->api->callsTo('POST', '/api/v1/areas/'.$id.'/takeOutOfService')[0]['body']);
        $this->api->respond('POST', '/api/v1/areas/'.$id.'/returnToService', 200, self::area('door', 'Main building'));
        $this->delete('/admin/areas/'.$id.'/out-of-service', ['etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/areas/'.$id.'/returnToService'));
    }

    public function test_take_out_of_service_sends_the_tag_it_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_area_as_it_stands(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $id = A::id('door');
        $page = 'http://localhost/admin/areas/'.$id;
        $newer = '"r0000000000000000000000000000beef"';
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, self::area('door', 'Main building'));
        $this->api->respond('POST', '/api/v1/areas/'.$id.'/takeOutOfService', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, ['etag' => $newer, 'name' => 'Main hall'] + self::area('door', 'Main building'));

        $this->get($page.'/out-of-service')->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->call('PUT', $page.'/out-of-service', ['reason' => 'Lock broken', 'etag' => self::TAG], [], [], InPlace::fromModal($page))->assertRedirect($page.'/out-of-service');

        $this->assertSame(self::TAG, $this->api->callsTo('POST', '/api/v1/areas/'.$id.'/takeOutOfService')[0]['headers']['If-Match'] ?? null);
        $form = $this->get($page.'/out-of-service')->assertOk();
        $form->assertSeeInOrder(['Stop access at Main hall', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('value="Lock broken"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_retiring_a_tool_with_hardware_shows_the_apis_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('laser');
        $this->api->respond('DELETE', '/api/v1/tools/'.$id, 422, A::refusal('stillInUse', 'Hardware is still located at this tool. Move it or delete it first.'));
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser engraver')]));

        $this->from('http://localhost/admin/tools')->delete('/admin/tools/'.$id, ['etag' => self::TAG])->assertRedirect('http://localhost/admin/tools');
        $this->get('/admin/tools')->assertSee('Hardware is still located at this tool. Move it or delete it first.');
    }

    public function test_a_press_on_the_list_comes_back_to_the_list_in_place_with_a_refusal_inside_it(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $list = 'http://localhost/admin/tools';
        $id = A::id('saw');
        $this->api->respond('POST', '/api/v1/tools/'.$id.'/returnToService', 200, self::tool('saw', 'Track saw'));
        $this->api->respond('DELETE', '/api/v1/tools/'.$id, 422, A::refusal('stillInUse', 'Hardware is still located at this tool. Move it or delete it first.'));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([self::tool('saw', 'Track saw')]));

        $this->call('DELETE', $list.'/'.$id.'/out-of-service', ['etag' => self::TAG], [], [], InPlace::pressed('placesList', $list))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $list);
        $html = (string) $this->get($list, InPlace::read('placesList'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-target="placesList" data-testid="takeOutOfService"', InPlace::part($html, 'placesList'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/tools/'.$id.'/returnToService'), 'Return to service makes one call.');

        $this->call('DELETE', $list.'/'.$id, ['etag' => self::TAG], [], [], InPlace::pressed('placesList', $list))->assertRedirect($list);
        $refused = InPlace::part((string) $this->get($list, InPlace::read('placesList'))->getContent(), 'placesList');
        $this->assertStringContainsString('data-testid="placeActRefused"', $refused);
        $this->assertStringContainsString('Hardware is still located at this tool. Move it or delete it first.', $refused);
    }

    public function test_the_saves_of_edit_and_take_out_of_service_come_back_to_the_page_they_were_opened_on(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $id = A::id('saw');
        $page = 'http://localhost/admin/tools/'.$id;
        $this->api->respond('POST', '/api/v1/tools/'.$id.'/takeOutOfService', 200, ['inService' => false, 'outOfServiceReason' => 'Blade', 'outOfServiceSince' => self::moment()] + self::tool('saw', 'Track saw'));
        $this->api->respond('POST', '/api/v1/tools/'.$id.'/takeOutOfService', 200, ['inService' => false, 'outOfServiceReason' => 'Blade', 'outOfServiceSince' => self::moment()] + self::tool('saw', 'Track saw'));
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, ['hardware' => [], 'inService' => false, 'outOfServiceReason' => 'Blade', 'outOfServiceSince' => self::moment()] + self::tool('saw', 'Track saw'));

        $this->call('PUT', $page.'/out-of-service', ['reason' => 'Blade', 'etag' => self::TAG], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowPlace::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPlace::WHOLE);
        $this->assertStringContainsString('data-testid="returnToService"', $parts['placeHead']);
        $this->assertStringContainsString('Blade', $parts['placeBody']);
        $this->assertStringNotContainsString('data-testid="done"', $html);

        $this->call('PUT', $page.'/out-of-service', ['reason' => 'Blade', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/tools?cursor=next'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/tools?cursor=next');
    }

    public function test_a_press_keeps_the_lists_page_and_a_referer_of_another_host_or_none_changes_nothing(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService']);
        $id = A::id('saw');
        for ($i = 0; $i < 3; $i++) {
            $this->api->respond('DELETE', '/api/v1/tools/'.$id, 200, ['retiredAt' => self::moment()] + self::tool('saw', 'Track saw'));
        }

        $this->call('DELETE', 'http://localhost/admin/tools/'.$id, ['etag' => self::TAG], [], [], InPlace::pressed('placesList', 'http://localhost/admin/tools?cursor=next'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/tools?cursor=next');
        $this->call('DELETE', 'http://localhost/admin/tools/'.$id, ['etag' => self::TAG], [], [], InPlace::pressed('placesList', 'http://elsewhere.example/admin/tools?cursor=next'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/tools/'.$id);
        $this->delete('http://localhost/admin/tools/'.$id, ['etag' => self::TAG])->assertRedirect('http://localhost/admin/tools/'.$id);
    }

    public function test_giving_a_role_offers_reaches_everything_or_one_area_and_sends_the_limit(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin', 'access.area.view']);
        $personId = A::id('sam');
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sam Steward'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([self::area('main', 'Main building'), self::area('wood', 'Wood shop', parent: 'main')]));

        $form = $this->get('/admin/roles/people/'.$personId.'/give');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Give a role', 'Role', 'Shop steward', 'Reaches', 'Everything', 'Main building', 'Wood shop', 'An area reaches that area and everything inside it.', 'Ends']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/roleGrants', 422, A::refusal('ownRoles', 'You cannot change your own roles.'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, A::person('signedIn', 'Signed In'));
        $this->from('/admin/roles/people/'.$this->personId)->post('/admin/roles/people/'.$this->personId, ['roleId' => A::id('steward'), 'endsAt' => '', 'limit' => 'area:'.A::id('wood')]);
        $this->assertSame(['roleId' => A::id('steward'), 'limit' => ['type' => 'area', 'recordId' => A::id('wood')]], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/roleGrants')[0]['body']);
    }

    public function test_the_hardware_page_says_a_piece_is_out_of_service_with_the_reason(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([['location' => ['type' => 'tool', 'id' => A::id('laser'), 'etag' => '"rcbb6527118201ee9c502da65cfe2f546"', 'name' => 'Laser engraver'], 'inService' => false, 'outOfServiceReason' => 'Lens cracked'] + self::piece('front', 'Laser reader')]));

        $page = $this->get('/admin/hardware');

        $page->assertSeeInOrder(['Laser reader', 'Reader', 'Laser engraver', 'Online', 'Out of service', 'Lens cracked']);
    }

    /**
     * A tool as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?array<string, string>  $area  Its area's summary; null for none.
     * @return array<string, mixed>
     */
    public static function tool(string $word, string $name, ?array $area = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd36b7b3110816836da70cca8c8386b79"', 'name' => $name, 'area' => $area, 'inService' => true, 'outOfServiceReason' => null, 'outOfServiceSince' => null, 'outOfServiceInheritedFrom' => null,
            'inUse' => false, 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400, 'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment(),
        ];
    }

    /**
     * An area as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $parent  The word of the area it is inside; null for the top.
     * @param  ?array<string, mixed>  $address  The address in force; null for none.
     * @param  ?array<string, string>  $addressFrom  The area its address is taken from; null for its own.
     * @param  ?array<string, string>  $markFrom  The area whose mark is in force, with its reason; null for none.
     * @return array<string, mixed>
     */
    public static function area(string $word, string $name, ?string $parent = null, ?array $address = null, ?array $addressFrom = null, ?array $markFrom = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd36b7b3110816836da70cca8c8386b79"', 'name' => $name, 'parent' => $parent === null ? null : ['id' => A::id($parent), 'etag' => '"ra47cf0e5b40af1b21ea8e9848e598129"', 'name' => ucfirst($parent)],
            'address' => $address, 'addressInheritedFrom' => $addressFrom,
            'inService' => $markFrom === null, 'outOfServiceReason' => $markFrom === null ? null : 'Dust collector off', 'outOfServiceSince' => $markFrom === null ? null : self::moment(), 'outOfServiceInheritedFrom' => $markFrom,
            'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment(), 'requirements' => [],
        ];
    }

    /**
     * Assert that a page draws a control disabled, with the kit's sentence, for want of a permission.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testid  The control's `data-testid`.
     */
    public static function assertDrawnDisabled(TestResponse $page, string $testid): void
    {
        self::assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$testid.'">/', (string) $page->getContent(), $testid.' is drawn disabled.');
    }

    /**
     * The moment the test's answers carry, now as the clock reads it.
     */
    public static function moment(): string
    {
        return CarbonImmutable::now('UTC')->startOfMinute()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * How deep each row of the Areas page is drawn, in the order drawn.
     *
     * @param  string  $html  The page.
     * @return list<string>
     */
    private static function depths(string $html): array
    {
        preg_match_all('/data-testid="placeRow" data-depth="(\d+)"/', $html, $found);

        return $found[1];
    }

    /**
     * A reader as the API answers it, online and located nowhere.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function piece(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd36b7b3110816836da70cca8c8386b79"', 'name' => $name, 'createdAt' => self::moment(), 'type' => 'reader', 'credentialTypes' => ['badge', 'sessionPass'], 'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null,
            'state' => 'online', 'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }
}
