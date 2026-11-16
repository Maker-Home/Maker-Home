<?php

declare(strict_types=1);

namespace Tests\Feature\Shops;

/**
 * A shop steward, whose role is limited to one shop (docs/design.md D109, D126, ACC-29, PRM-5): each list
 * holds that shop's records alone; another shop's record, and one that belongs to no shop, is not found;
 * making one in another shop is refused as an unknown reference, and making one in no shop as a missing
 * permission. The steward manages the tools, areas and hardware of their shop and marks them out of
 * service, and makes no shop.
 */
final class ShopStewardTest extends ShopsTestCase
{
    public function test_each_list_holds_the_stewards_shop_alone(): void
    {
        $admin = $this->manager();
        $own = $this->shop($admin['headers']);
        $other = $this->shop($admin['headers']);
        $steward = $this->steward($own);
        $ownArea = $this->area($admin['headers'], $own);
        $ownTool = $this->tool($admin['headers'], $own, $ownArea);
        $this->tool($admin['headers'], $other);
        $this->tool($admin['headers']);
        $this->area($admin['headers'], $other);
        $this->area($admin['headers']);
        $ownReader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $ownReader['id'], 'tool', $ownTool)->assertStatus(200);
        $this->addReader($admin['headers']);

        $this->assertSame([$own], $this->ids($this->callOperation('GET', '/api/v1/shops', headers: $steward['headers'])));
        $this->assertSame([$ownTool], $this->ids($this->callOperation('GET', '/api/v1/tools', headers: $steward['headers'])));
        $this->assertSame([$ownArea], $this->ids($this->callOperation('GET', '/api/v1/areas', headers: $steward['headers'])));
        $hardware = $this->callOperation('GET', '/api/v1/hardware', headers: $steward['headers']);
        $this->assertSame([$ownReader['id']], $this->ids($hardware));
        $this->assertAnswersAsDeclared($hardware);
        $this->assertSame([$own, 'tool'], [$hardware->json('items.0.shop.id'), $hardware->json('items.0.location.type')]);
        $this->assertSame([], $this->ids($this->callOperation('GET', '/api/v1/tools?shopId='.$other, headers: $steward['headers'])), 'A filter reaches nothing the steward may not see.');
    }

    public function test_another_shops_record_and_one_of_no_shop_are_not_found_as_none_is(): void
    {
        $admin = $this->manager();
        $own = $this->shop($admin['headers']);
        $other = $this->shop($admin['headers']);
        $steward = $this->steward($own);
        $otherTool = $this->tool($admin['headers'], $other);
        $loneTool = $this->tool($admin['headers']);
        $otherArea = $this->area($admin['headers'], $other);
        $otherReader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $otherReader['id'], 'tool', $otherTool)->assertStatus(200);
        $nobody = $this->callOperation('GET', '/api/v1/tools/'.$this->ids->next()->value, headers: $steward['headers'])->assertStatus(404);

        foreach (['/api/v1/tools/'.$otherTool, '/api/v1/tools/'.$loneTool, '/api/v1/areas/'.$otherArea, '/api/v1/hardware/'.$otherReader['id']] as $path) {
            $this->assertSame($nobody->json('error'), $this->callOperation('GET', $path, headers: $steward['headers'])->assertStatus(404)->json('error'), $path);
        }
        $this->callOperation('PATCH', '/api/v1/shops/'.$other, ['name' => 'Mine now'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', '/api/v1/tools/'.$otherTool.'/outOfServiceMark', ['reason' => 'Not mine'], $steward['headers'])->assertStatus(404);
    }

    public function test_the_steward_makes_and_manages_in_their_own_shop_alone(): void
    {
        $admin = $this->manager();
        $own = $this->shop($admin['headers']);
        $other = $this->shop($admin['headers']);
        $steward = $this->steward($own);
        $otherArea = $this->area($admin['headers'], $other);

        $toolId = $this->tool($steward['headers'], $own);
        $this->area($steward['headers'], $own);
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Elsewhere', 'shopId' => $other], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Elsewhere', 'shopId' => $own, 'areaId' => $otherArea], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Nowhere'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/areas', ['name' => 'Nowhere'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/shops', ['name' => 'My own'], $steward['headers'])->assertStatus(403);
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['shopId' => $other], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['shopId' => null], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', '/api/v1/tools/'.$toolId.'/outOfServiceMark', ['reason' => 'Belt off'], $steward['headers'])->assertStatus(200)->assertJsonPath('inService', false);

        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader here', 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $toolId]], $steward['headers'])->assertStatus(201);
        $this->assertSame([$toolId, $own], [$added->json('hardware.location.id'), $added->json('hardware.shop.id')]);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader nowhere', 'type' => 'reader'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader for the shop', 'type' => 'reader', 'shopId' => $own], $steward['headers'])->assertStatus(201)->assertJsonPath('hardware.shop.id', $own);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader there', 'type' => 'reader', 'shopId' => $other], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_steward_moves_hardware_within_their_shop_and_never_into_or_out_of_it(): void
    {
        $admin = $this->manager();
        $own = $this->shop($admin['headers']);
        $other = $this->shop($admin['headers']);
        $steward = $this->steward($own);
        $first = $this->tool($admin['headers'], $own);
        $second = $this->tool($admin['headers'], $own);
        $elsewhere = $this->tool($admin['headers'], $other);
        $loneArea = $this->area($admin['headers']);
        $piece = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $piece['id'], 'tool', $first)->assertStatus(200);

        $this->locate($steward['headers'], $piece['id'], 'tool', $second)->assertStatus(200)->assertJsonPath('location.id', $second);
        $this->locate($steward['headers'], $piece['id'], 'tool', $elsewhere)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->locate($steward['headers'], $piece['id'], 'area', $loneArea)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('DELETE', '/api/v1/hardware/'.$piece['id'].'/location', headers: $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $theirs = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Bench reader', 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $first]], $steward['headers'])->assertStatus(201)->json('hardware.id');
        $this->callOperation('DELETE', '/api/v1/hardware/'.$theirs.'/location', headers: $steward['headers'])->assertStatus(200)->assertJsonPath('location', null);
        $this->callOperation('GET', '/api/v1/hardware/'.$theirs, headers: $steward['headers'])->assertStatus(200)->assertJsonPath('shop.id', $own);
    }
}
