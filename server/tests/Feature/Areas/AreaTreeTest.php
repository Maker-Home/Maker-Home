<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

/**
 * The tree of areas (docs/design.md D285, ACC-29): areas nest four levels deep at most and never in a
 * loop, so a fifth level, a move that would push an area inside onto a fifth, a move into the area itself
 * or into an area inside it, and a retired parent are each refused; and an address left empty is taken
 * from the nearest area above that has one, with the area it is taken from named.
 */
final class AreaTreeTest extends AreasTestCase
{
    public function test_a_fifth_level_is_refused_on_making_and_on_moving(): void
    {
        $admin = $this->manager();
        $four = $this->chain($admin['headers'], 4);

        $refused = $this->callOperation('POST', '/api/v1/areas', ['name' => 'Cupboard', 'parentId' => $four[3]], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->assertRespondsAsDeclared($refused);
        $this->assertArrayHasKey('parentId', (array) $refused->json('error.fields'));
        $two = $this->chain($admin['headers'], 2);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$two[0], ['parentId' => $four[2]], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$two[0], ['parentId' => $four[3]], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$two[0], ['parentId' => $four[1]], $admin['headers'])->assertStatus(200)->assertJsonPath('parent.id', $four[1]);
        $this->callOperation('GET', '/api/v1/areas/'.$two[1], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('parent.id', $two[0]);
    }

    public function test_a_move_into_the_area_itself_or_an_area_inside_it_is_refused(): void
    {
        $admin = $this->manager();
        [$top, $middle, $bottom] = $this->chain($admin['headers'], 3);

        $this->assertRespondsAsDeclared($this->callOperationFromRead('PATCH', '/api/v1/areas/'.$top, ['parentId' => $top], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed'));
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$top, ['parentId' => $bottom], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$middle, ['parentId' => $bottom, 'name' => 'Kept'], $admin['headers'])->assertStatus(422);
        $this->assertNotSame('Kept', $this->callOperation('GET', '/api/v1/areas/'.$middle, headers: $admin['headers'])->json('name'), 'A refused move changes nothing.');
        $this->callOperation('GET', '/api/v1/areas/'.$top, headers: $admin['headers'])->assertJsonPath('parent', null);
    }

    public function test_a_retired_parent_is_not_found(): void
    {
        $admin = $this->manager();
        $retired = $this->area($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retired, headers: $admin['headers'])->assertStatus(200);
        $areaId = $this->area($admin['headers']);

        $this->callOperation('POST', '/api/v1/areas', ['name' => 'Room', 'parentId' => $retired], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$areaId, ['parentId' => $retired], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_an_address_is_its_own_or_taken_from_the_nearest_above_cleared_and_then_taken_or_none_anywhere(): void
    {
        $admin = $this->manager();
        $site = ['lines' => ['1 Main Street'], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00001', 'country' => 'US'];
        $annex = ['lines' => ['2 Side Street', 'Back entrance'], 'city' => 'Springfield', 'region' => 'State', 'postalCode' => '00002', 'country' => 'US'];
        $top = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Site', 'address' => $site], $admin['headers'])->assertStatus(201)->assertJsonPath('address', $site)->assertJsonPath('addressInheritedFrom', null)->json('id');
        $building = $this->area($admin['headers'], $top);
        $room = $this->area($admin['headers'], $building);

        $read = $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([$site, $top], [$read->json('address'), $read->json('addressInheritedFrom.id')], 'Taken from the nearest area above that has one.');
        $own = $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['address' => $annex], $admin['headers'])->assertStatus(200);
        $this->assertSame([$annex, null], [$own->json('address'), $own->json('addressInheritedFrom')]);
        $this->assertSame([$annex, $building], [$this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('address'), $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('addressInheritedFrom.id')]);
        $cleared = $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['address' => null], $admin['headers'])->assertStatus(200);
        $this->assertSame([$site, $top], [$cleared->json('address'), $cleared->json('addressInheritedFrom.id')], 'Cleared, it is taken from above again.');
        $alone = $this->callOperation('GET', '/api/v1/areas/'.$this->area($admin['headers']), headers: $admin['headers']);
        $this->assertSame([null, null], [$alone->json('address'), $alone->json('addressInheritedFrom')], 'None anywhere.');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['address' => ['lines' => [], 'city' => 'X', 'region' => 'X', 'postalCode' => '1', 'country' => 'US']], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['address' => [...$site, 'country' => 'usa']], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['address' => [...$site, 'floor' => '2']], $admin['headers'])->assertStatus(400);
    }
}
