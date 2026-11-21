<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

/**
 * An area's steward, whose role is limited to one area (docs/design.md D126, D284, D285, ACC-29, PRM-5):
 * the holding reaches the area and everything inside it, two levels down among them; each list holds those
 * alone; a sibling, the area above and a record in no area are not found; the area above is still named as
 * the parent; making one elsewhere is refused as an unknown reference, and making one at the top or in no
 * area as a missing permission. The steward changes, marks and retires their own area, makes no area at the
 * top and never moves their own area, since every area they reach is inside it.
 */
final class AreaStewardTest extends AreasTestCase
{
    public function test_each_list_holds_the_stewards_area_and_everything_inside_it_alone(): void
    {
        $admin = $this->manager();
        [$building, $own, $room, $bench] = $this->chain($admin['headers'], 4);
        $sibling = $this->area($admin['headers'], $building);
        $steward = $this->steward($own);
        $deepTool = $this->tool($admin['headers'], $bench);
        $this->tool($admin['headers'], $sibling);
        $this->tool($admin['headers']);
        $ownReader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $ownReader['id'], 'tool', $deepTool)->assertStatus(200);
        $this->addReader($admin['headers']);
        $atRoom = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Spare '.$own, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $room]], $admin['headers'])->assertStatus(201)->json('hardware.id');

        $this->assertEqualsCanonicalizing([$own, $room, $bench], $this->ids($this->callOperation('GET', '/api/v1/areas', headers: $steward['headers'])));
        $this->assertSame([$deepTool], $this->ids($this->callOperation('GET', '/api/v1/tools', headers: $steward['headers'])));
        $hardware = $this->callOperation('GET', '/api/v1/hardware', headers: $steward['headers']);
        $this->assertEqualsCanonicalizing([$ownReader['id'], $atRoom], $this->ids($hardware));
        $this->assertAnswersAsDeclared($hardware);
        $this->assertSame([], $this->ids($this->callOperation('GET', '/api/v1/tools?areaId='.$sibling, headers: $steward['headers'])), 'A filter reaches nothing the steward may not see.');
        $this->assertSame([$deepTool], $this->ids($this->callOperation('GET', '/api/v1/tools?areaId='.$building, headers: $steward['headers'])));
        $read = $this->callOperation('GET', '/api/v1/areas/'.$own, headers: $steward['headers'])->assertStatus(200);
        $this->assertSame($building, $read->json('parent.id'), 'The area above is named, though the steward may not read it.');
    }

    public function test_a_sibling_the_area_above_and_a_record_in_no_area_are_not_found_as_none_is(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $sibling = $this->area($admin['headers'], $building);
        $steward = $this->steward($own);
        $siblingTool = $this->tool($admin['headers'], $sibling);
        $loneTool = $this->tool($admin['headers']);
        $siblingReader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $siblingReader['id'], 'tool', $siblingTool)->assertStatus(200);
        $nobody = $this->callOperation('GET', '/api/v1/tools/'.$this->ids->next()->value, headers: $steward['headers'])->assertStatus(404);

        foreach (['/api/v1/tools/'.$siblingTool, '/api/v1/tools/'.$loneTool, '/api/v1/areas/'.$sibling, '/api/v1/areas/'.$building, '/api/v1/hardware/'.$siblingReader['id']] as $path) {
            $this->assertSame($nobody->json('error'), $this->callOperation('GET', $path, headers: $steward['headers'])->assertStatus(404)->json('error'), $path);
        }
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$building, ['name' => 'Mine now'], $steward['headers'])->assertStatus(404);
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$siblingTool.'/outOfServiceMark', ['reason' => 'Not mine'], $steward['headers'])->assertStatus(404);
    }

    public function test_the_steward_keeps_their_own_area_and_makes_only_inside_it(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $sibling = $this->area($admin['headers'], $building);
        $steward = $this->steward($own);

        $room = $this->area($steward['headers'], $own);
        $deeper = $this->area($steward['headers'], $room);
        $toolId = $this->tool($steward['headers'], $deeper);
        $this->callOperation('POST', '/api/v1/areas', ['name' => 'Elsewhere', 'parentId' => $sibling], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/areas', ['name' => 'A site'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Nowhere'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Elsewhere', 'areaId' => $sibling], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => null], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => $own], $steward['headers'])->assertStatus(200)->assertJsonPath('area.id', $own);

        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$own, ['parentId' => $sibling], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$own, ['parentId' => $room], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$own, ['parentId' => null], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$deeper, ['parentId' => $own], $steward['headers'])->assertStatus(200)->assertJsonPath('parent.id', $own);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$own, ['name' => 'Wood shop '.$own], $steward['headers'])->assertStatus(200)->assertJsonPath('name', 'Wood shop '.$own);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$own.'/outOfServiceMark', ['reason' => 'Dust collector off'], $steward['headers'])->assertStatus(200)->assertJsonPath('inService', false);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$own.'/outOfServiceMark', headers: $steward['headers'])->assertStatus(200)->assertJsonPath('inService', true);

        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader here', 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $toolId]], $steward['headers'])->assertStatus(201);
        $this->assertSame([$toolId, $own], [$added->json('hardware.location.id'), $added->json('hardware.area.id')]);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader nowhere', 'type' => 'reader'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader in the room', 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $room]], $steward['headers'])->assertStatus(201)->assertJsonPath('hardware.area.id', $room);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader there', 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $sibling]], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        foreach ([(string) $added->json('hardware.id') => 'hardware', $toolId => 'tools'] as $id => $path) {
            $this->callOperationFromRead('DELETE', '/api/v1/'.$path.'/'.$id, headers: $admin['headers'])->assertStatus(200);
        }
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$deeper, headers: $steward['headers'])->assertStatus(200);
    }

    public function test_a_steward_moves_hardware_within_their_area_and_never_out_of_it(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $inside = $this->area($admin['headers'], $own);
        $steward = $this->steward($own);
        $first = $this->tool($admin['headers'], $own);
        $second = $this->tool($admin['headers'], $inside);
        $elsewhere = $this->tool($admin['headers'], $this->area($admin['headers'], $building));
        $piece = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $piece['id'], 'tool', $first)->assertStatus(200);

        $this->locate($steward['headers'], $piece['id'], 'tool', $second)->assertStatus(200)->assertJsonPath('location.id', $second);
        $this->locate($steward['headers'], $piece['id'], 'tool', $elsewhere)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->locate($steward['headers'], $piece['id'], 'area', $building)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$piece['id'].'/location', headers: $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $theirs = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Bench reader', 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $inside]], $steward['headers'])->assertStatus(201)->json('hardware.id');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$theirs.'/location', headers: $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/hardware/'.$theirs, headers: $steward['headers'])->assertStatus(200)->assertJsonPath('location.id', $inside);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$theirs.'/location', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('area', null);
        $this->callOperation('GET', '/api/v1/hardware/'.$theirs, headers: $steward['headers'])->assertStatus(404);
    }
}
