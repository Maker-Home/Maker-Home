<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nobody moves through retiring an area what they could not move by itself (docs/design.md ACC-29, HW-5,
 * PRM-7, P12): each type of thing inside asks what moving one of it by hand asks. A caller who may manage
 * areas alone retires an empty area, or one with areas inside; tools inside ask the permission that
 * changing a tool asks, and hardware the permission that locating hardware asks, each refused
 * `permissionMissing` naming it, with nothing moved and nothing retired; with all of them everything
 * moves. Hardware inside asks the recent reauthentication that locating hardware declares, and a retiring
 * that moves none asks none. An integration key is judged by its permissions and by nothing else.
 */
final class RetireAreaPermissionsTest extends AreasTestCase
{
    public function test_area_manage_alone_retires_an_empty_area_and_one_with_areas_inside(): void
    {
        $admin = $this->manager();
        $key = $this->key(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $target = $this->area($admin['headers']);
        $empty = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);

        $this->retire($key, $empty, $target)->assertStatus(200);
        $this->assertAnswersAsDeclared($this->retire($key, $shop, $target)->assertStatus(200));
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'));
    }

    public function test_tools_inside_ask_the_permission_that_moving_a_tool_asks_and_nothing_moves_without_it(): void
    {
        $admin = $this->manager();
        $key = $this->key(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);

        $refused = $this->retire($key, $shop, $target)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.tool.manage');
        $this->assertAnswersAsDeclared($refused);
        $this->assertNothingMoved($admin['headers'], $shop, $room, $tool);
    }

    public function test_hardware_inside_asks_the_permission_that_moving_hardware_asks_and_nothing_moves_without_it(): void
    {
        $admin = $this->manager();
        $key = $this->key(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);

        $this->retire($key, $shop, $target)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->assertNothingMoved($admin['headers'], $shop, $room, $tool);
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.id'));
    }

    public function test_with_every_permission_moving_asks_everything_inside_moves(): void
    {
        $admin = $this->manager();
        $key = $this->key(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.create', 'access.hardwareRelease.delete']);
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);

        $this->retire($key, $shop, $target)->assertStatus(200);
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'));
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.id'));
    }

    public function test_hardware_inside_asks_the_reauthentication_that_locating_hardware_declares_and_a_retiring_without_hardware_asks_none(): void
    {
        $admin = $this->manager();
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);
        $toolsOnly = $this->area($admin['headers']);
        $saw = $this->tool($admin['headers'], $toolsOnly);

        $this->reauthentications->given = false;
        $refused = $this->retire($admin['headers'], $shop, $target)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertAnswersAsDeclared($refused);
        $this->assertNothingMoved($admin['headers'], $shop, $room, $tool);
        $this->retire($admin['headers'], $toolsOnly, $target)->assertStatus(200);
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/tools/'.$saw, headers: $admin['headers'])->json('area.id'));
        $this->reauthentications->given = true;
        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<string>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => $permissions,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $maker['headers'])->assertStatus(201);

        return $this->withKey((string) $made->json('key'));
    }

    /**
     * Retire an area through the operation, with the area that takes what is inside.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $areaId  The area.
     * @param  string  $moveTo  The area that takes what is inside.
     * @return TestResponse<Response>
     */
    private function retire(array $as, string $areaId, string $moveTo): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$areaId.'?moveTo='.$moveTo, headers: $as);
    }

    /**
     * Assert that an area was not retired and that its area and tool inside stayed.
     *
     * @param  array<string, string>  $as  An admin's headers.
     * @param  string  $areaId  The area.
     * @param  string  $roomId  An area inside it.
     * @param  string  $toolId  A tool of it.
     */
    private function assertNothingMoved(array $as, string $areaId, string $roomId, string $toolId): void
    {
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$areaId, headers: $as)->json('retiredAt'));
        $this->assertSame($areaId, $this->callOperation('GET', '/api/v1/areas/'.$roomId, headers: $as)->json('parent.id'));
        $this->assertSame($areaId, $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $as)->json('area.id'));
    }
}
