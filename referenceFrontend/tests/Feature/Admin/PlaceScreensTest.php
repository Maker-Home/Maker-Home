<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The pages of tools, areas and shops, and moving hardware (docs/design.md ACC-29, ACC-12, HW-5, D126),
 * with the client faked: the Tools page with each tool's shop, area and status in plain words; a tool's
 * page with its Hardware card and Add hardware here; the Areas page with Outside door; the forms that add,
 * edit and take out of service, each sending what the operation takes; Return to service and Retire; the
 * Shops page; the Move form, which asks the reauthentication; and the menu entries of the Access group. A viewer is
 * offered nothing to change.
 */
final class PlaceScreensTest extends AdminScreenTestCase
{
    public function test_the_tools_page_names_each_tools_shop_area_and_status_and_offers_what_the_person_may_do(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage', 'access.outOfService.mark']);
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([
            self::tool('laser', 'Laser cutter', shop: ['id' => A::id('wood'), 'name' => 'Wood shop'], area: ['id' => A::id('room'), 'name' => 'Wood room']),
            ['inService' => false, 'outOfServiceReason' => 'Blade being replaced', 'outOfServiceSince' => self::moment()] + self::tool('saw', 'Table saw'),
            ['retiredAt' => self::moment()] + self::tool('old', 'Old drill'),
        ]));

        $page = $this->get('/admin/tools');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Tools');
        $page->assertSee('A tool is a machine that access is controlled to, such as a laser cutter.');
        $page->assertSeeInOrder(['Name', 'Shop', 'Area', 'Status']);
        $page->assertSeeInOrder(['Laser cutter', 'Wood shop', 'Wood room', 'In service', 'Edit', 'Take out of service', 'Retire']);
        $page->assertSeeInOrder(['Table saw', 'None', 'None', 'Out of service', 'Blade being replaced', 'Since', 'Return to service']);
        $page->assertSeeInOrder(['Old drill', 'Retired']);
        $page->assertSee('href="http://localhost/admin/tools/new" data-mh-modal', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="retirePlace"'), 'A retired tool is offered nothing.');
        $page->assertDontSee('not built yet');
    }

    public function test_a_viewer_is_offered_nothing_to_change(): void
    {
        $this->signInHolding(['access.tool.view', 'access.area.view', 'access.shop.view']);
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser cutter')]));
        $this->api->answer('GET', '/api/v1/shops', 200, A::list([self::shop('wood', 'Wood shop')]));

        $tools = $this->get('/admin/tools');
        $shops = $this->get('/admin/shops');

        foreach (['addPlace', 'editPlace', 'takeOutOfService', 'retirePlace'] as $testid) {
            $tools->assertDontSee('data-testid="'.$testid.'"', false);
        }
        $shops->assertSee('Wood shop')->assertSee('In use');
        foreach (['addShop', 'renameShop', 'retireShop'] as $testid) {
            $shops->assertDontSee('data-testid="'.$testid.'"', false);
        }
        self::assertMenuOffers($shops, 'Shops');
        self::assertMenuOffers($shops, 'Areas');
    }

    public function test_a_tools_page_shows_its_hardware_and_offers_add_hardware_here(): void
    {
        $this->signInHolding(['access.tool.view', 'access.hardware.view', 'access.hardware.manage', 'access.outOfService.mark']);
        $id = A::id('laser');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['hardware' => [self::piece('front', 'Laser reader')], 'inService' => false, 'outOfServiceReason' => 'Lens cracked', 'outOfServiceSince' => self::moment()] + self::tool('laser', 'Laser cutter'));

        $page = $this->get('/admin/tools/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Laser cutter', 'Shop', 'None', 'Area', 'None', 'Status', 'Out of service', 'Lens cracked', 'Every scan here is refused until it is returned to service.']);
        $page->assertSeeInOrder(['Hardware', 'Name', 'Type', 'Status', 'Demonstration', 'Laser reader', 'Reader', 'Online', 'None']);
        $page->assertSee('href="http://localhost/admin/hardware/new?location=tool%3A'.$id.'"', false)->assertSee('Add hardware here');
        $page->assertSee('data-testid="returnToService"', false)->assertDontSee('data-testid="editPlace"', false);
    }

    public function test_a_tools_page_left_without_hardware_says_so_and_offers_no_add(): void
    {
        $this->signInHolding(['access.tool.view']);
        $id = A::id('laser');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser cutter'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSee('You may not see the hardware here.')->assertDontSee('Add hardware here');
    }

    public function test_adding_a_tool_sends_its_name_shop_and_area_and_editing_sends_none_for_none(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $this->api->answer('GET', '/api/v1/shops', 200, A::list([self::shop('wood', 'Wood shop'), ['retiredAt' => self::moment()] + self::shop('old', 'Old shop')]));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([self::area('room', 'Wood room')]));

        $form = $this->get('/admin/tools/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a tool', 'Name', 'Shop', 'None', 'Wood shop', 'Area', 'None', 'Wood room'])->assertDontSee('Old shop')->assertSee('name="idempotencyKey"', false);
        $this->api->answer('POST', '/api/v1/tools', 201, self::tool('laser', 'Laser cutter'));
        $this->post('/admin/tools', ['name' => 'Laser cutter', 'shopId' => A::id('wood'), 'areaId' => A::id('room'), 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/tools');
        $this->assertSame(['name' => 'Laser cutter', 'shopId' => A::id('wood'), 'areaId' => A::id('room')], $this->api->callsTo('POST', '/api/v1/tools')[0]['body']);

        $id = A::id('laser');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser cutter'));
        $this->get('/admin/tools/'.$id.'/edit')->assertSee('Edit a tool')->assertSee('value="Laser cutter"', false);
        $this->api->answer('PATCH', '/api/v1/tools/'.$id, 200, self::tool('laser', 'Laser 2'));
        $this->patch('/admin/tools/'.$id, ['name' => 'Laser 2', 'shopId' => '', 'areaId' => ''])->assertRedirect('/admin/tools');
        $this->assertSame(['name' => 'Laser 2', 'shopId' => null, 'areaId' => null], $this->api->callsTo('PATCH', '/api/v1/tools/'.$id)[0]['body']);
    }

    public function test_a_refused_tool_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $this->api->answer('GET', '/api/v1/shops', 200, A::list([self::shop('wood', 'Wood shop')]));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/tools', 403, A::refusal('permissionMissing', 'Choose your own shop for this tool.', permission: 'access.tool.manage'));

        $this->assertBackWithRefusal($this->from('/admin/tools/new')->post('/admin/tools', ['name' => 'Saw', 'shopId' => '', 'areaId' => '', 'idempotencyKey' => str_repeat('b', 32)]), '/admin/tools/new', 'Choose your own shop for this tool.');
    }

    public function test_taking_an_area_out_of_service_sends_the_reason_and_returning_it_sends_nothing(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.outOfService.mark']);
        $id = A::id('door');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::area('door', 'Front door', true));

        $form = $this->get('/admin/areas/'.$id.'/outOfService');

        self::assertAdminPage($form);
        $form->assertSee('Take Front door out of service')->assertSee('Every scan here is refused until it is returned to service. A reader here shows the reason.')->assertSee('Reason');
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/outOfServiceMark', 200, ['inService' => false, 'outOfServiceReason' => 'Lock broken', 'outOfServiceSince' => self::moment()] + self::area('door', 'Front door', true));
        $this->put('/admin/areas/'.$id.'/outOfService', ['reason' => 'Lock broken'])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['reason' => 'Lock broken'], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/outOfServiceMark')[0]['body']);
        $this->api->answer('DELETE', '/api/v1/areas/'.$id.'/outOfServiceMark', 200, self::area('door', 'Front door', true));
        $this->delete('/admin/areas/'.$id.'/outOfService')->assertRedirect('/admin/areas/'.$id);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/areas/'.$id.'/outOfServiceMark'));
    }

    public function test_the_areas_page_says_which_are_outside_doors_and_the_form_sends_the_box(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([self::area('door', 'Front door', true), self::area('room', 'Classroom')]));

        $page = $this->get('/admin/areas');

        $page->assertSeeInOrder(['Name', 'Shop', 'Outside door', 'Status'])->assertSeeInOrder(['Front door', 'None', 'Yes', 'In service', 'Classroom', 'None', 'No', 'In service']);
        $this->api->answer('POST', '/api/v1/areas', 201, self::area('back', 'Back door', true));
        $this->post('/admin/areas', ['name' => 'Back door', 'shopId' => '', 'outsideDoor' => '1', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('/admin/areas');
        $this->assertSame(['name' => 'Back door', 'shopId' => null, 'outsideDoor' => true], $this->api->callsTo('POST', '/api/v1/areas')[0]['body']);
    }

    public function test_retiring_a_tool_with_hardware_shows_the_apis_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('laser');
        $this->api->answer('DELETE', '/api/v1/tools/'.$id, 422, A::refusal('stillInUse', 'Hardware is still located at this tool. Move it or retire it first.'));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser cutter')]));

        $this->from('/admin/tools')->delete('/admin/tools/'.$id)->assertRedirect('/admin/tools');
        $this->get('/admin/tools')->assertSee('Hardware is still located at this tool. Move it or retire it first.');
    }

    public function test_the_shops_page_adds_renames_and_retires_a_shop(): void
    {
        $this->signInHolding(['access.shop.view', 'access.shop.manage']);
        $this->api->answer('GET', '/api/v1/shops', 200, A::list([self::shop('wood', 'Wood shop'), ['retiredAt' => self::moment()] + self::shop('old', 'Old shop')]));

        $page = $this->get('/admin/shops');

        self::assertAdminPage($page);
        $page->assertSee('A shop is a group of tools and areas that a shop steward looks after, such as the wood shop.');
        $page->assertSeeInOrder(['Wood shop', 'In use', 'Rename', 'Retire', 'Old shop', 'Retired']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="retireShop"'));
        $this->api->answer('POST', '/api/v1/shops', 201, self::shop('metal', 'Welding shop'));
        $this->post('/admin/shops', ['name' => 'Welding shop', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('/admin/shops');
        $this->assertSame(['name' => 'Welding shop'], $this->api->callsTo('POST', '/api/v1/shops')[0]['body']);
        $this->get('/admin/shops/'.A::id('wood').'/rename')->assertSee('Rename the shop')->assertSee('Now called Wood shop.');
        $this->api->answer('PATCH', '/api/v1/shops/'.A::id('wood'), 200, self::shop('wood', 'Woodworking'));
        $this->patch('/admin/shops/'.A::id('wood'), ['name' => 'Woodworking'])->assertRedirect('/admin/shops');
        $this->api->answer('DELETE', '/api/v1/shops/'.A::id('wood'), 200, ['retiredAt' => self::moment()] + self::shop('wood', 'Woodworking'));
        $this->delete('/admin/shops/'.A::id('wood'))->assertRedirect('/admin/shops');
    }

    public function test_moving_hardware_offers_the_tools_and_areas_and_asks_the_reauthentication(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, ['location' => ['type' => 'area', 'id' => A::id('door'), 'name' => 'Front door']] + self::piece('front', 'Door reader'));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([self::tool('laser', 'Laser cutter')]));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([self::area('door', 'Front door', true)]));

        $form = $this->get('/admin/hardware/'.$id.'/location');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Move Door reader', 'Its key does not change.', 'Location', 'None', 'Tools', 'Laser cutter', 'Areas', 'Front door']);
        $form->assertSee('value="area:'.A::id('door').'" selected', false);
        $moved = ['location' => ['type' => 'tool', 'id' => A::id('laser'), 'name' => 'Laser cutter']] + self::piece('front', 'Door reader');
        $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/location', 200, $moved, '/admin/hardware/'.$id.'/location', 'PUT', '/admin/hardware/'.$id.'/location', ['location' => 'tool:'.A::id('laser')], 'setHardwareLocation', ['hardwareId' => $id])
            ->assertRedirect('/admin/hardware');
        $this->assertSame(['type' => 'tool', 'id' => A::id('laser')], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/location')[1]['body']);
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/location', 200, self::piece('front', 'Door reader'));
        $this->put('/admin/hardware/'.$id.'/location', ['location' => ''])->assertRedirect('/admin/hardware');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id.'/location'));
    }

    public function test_the_hardware_page_says_a_piece_is_out_of_service_with_the_reason(): void
    {
        $this->signInHolding(['access.hardware.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['location' => ['type' => 'tool', 'id' => A::id('laser'), 'name' => 'Laser cutter'], 'inService' => false, 'outOfServiceReason' => 'Lens cracked'] + self::piece('front', 'Laser reader')]));

        $page = $this->get('/admin/hardware');

        $page->assertSeeInOrder(['Laser reader', 'Reader', 'Laser cutter', 'Online', 'Out of service', 'Lens cracked']);
    }

    /**
     * A tool as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?array<string, string>  $shop  Its shop's summary; null for none.
     * @param  ?array<string, string>  $area  Its area's summary; null for none.
     * @return array<string, mixed>
     */
    public static function tool(string $word, string $name, ?array $shop = null, ?array $area = null): array
    {
        return [
            'id' => A::id($word), 'name' => $name, 'shop' => $shop, 'area' => $area, 'inService' => true, 'outOfServiceReason' => null, 'outOfServiceSince' => null,
            'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment(),
        ];
    }

    /**
     * An area as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $outsideDoor  Whether it is an outside door.
     * @return array<string, mixed>
     */
    public static function area(string $word, string $name, bool $outsideDoor = false): array
    {
        return [
            'id' => A::id($word), 'name' => $name, 'shop' => null, 'outsideDoor' => $outsideDoor, 'inService' => true, 'outOfServiceReason' => null, 'outOfServiceSince' => null,
            'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment(),
        ];
    }

    /**
     * A shop as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    public static function shop(string $word, string $name): array
    {
        return ['id' => A::id($word), 'name' => $name, 'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment()];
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
            'id' => A::id($word), 'name' => $name, 'createdAt' => self::moment(), 'type' => 'reader', 'location' => null, 'shop' => null, 'inService' => true, 'outOfServiceReason' => null,
            'state' => 'online', 'setUpExpiresAt' => null, 'lastSeenAt' => null, 'software' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * The moment the test's answers carry, now as the clock reads it.
     */
    private static function moment(): string
    {
        return CarbonImmutable::now('UTC')->startOfMinute()->format('Y-m-d\TH:i:s\Z');
    }
}
