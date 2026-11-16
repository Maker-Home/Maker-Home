<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;

/**
 * Locating hardware (docs/design.md HW-5, SEC-59, R605): a piece is located at a tool or an area, moved and
 * cleared, its key unchanged, behind a recent reauthentication; at most eight pieces are located at one place; a
 * retired place is not found; and a tool's read carries the pieces located there while a row of the list
 * does not, and leaves them out for a caller who may not see hardware.
 */
final class HardwareLocationTest extends AreasTestCase
{
    public function test_a_piece_is_located_moved_and_cleared_and_its_key_is_never_touched(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        $areaId = $this->area($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $keyBefore = $this->stored(IntegrationKey::class)->whereNull('revoked_at')->where('hardware_id', $this->pieceKey($reader['id']))->firstOrFail();

        $located = $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);
        $this->assertAnswersAsDeclared($located);
        $this->assertSame(['tool', $toolId, true, null], [$located->json('location.type'), $located->json('location.id'), $located->json('inService'), $located->json('area')]);
        $before = $this->hardwareEntries($reader['id'], 'updated');
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);
        $this->assertSame($before, $this->hardwareEntries($reader['id'], 'updated'), 'Being there already writes nothing.');
        $this->locate($admin['headers'], $reader['id'], 'area', $areaId)->assertStatus(200)->assertJsonPath('location.id', $areaId);
        $this->assertSame($areaId, $this->current($reader['key'])->json('hardware.location.id'));
        $this->callOperation('DELETE', '/api/v1/hardware/'.$reader['id'].'/location', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('location', null);

        $keyAfter = $keyBefore->fresh();
        $this->assertNotNull($keyAfter);
        $this->assertSame([null, $keyBefore->secret_hash], [$keyAfter->revoked_at, $keyAfter->secret_hash], 'The key is the same key throughout.');
        $this->current($reader['key'])->assertStatus(200);
    }

    public function test_moving_asks_a_recent_reauthentication_and_a_retired_place_or_piece_is_refused(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        $retiredTool = $this->tool($admin['headers']);
        $this->callOperation('DELETE', '/api/v1/tools/'.$retiredTool, headers: $admin['headers'])->assertStatus(200);
        $reader = $this->addReader($admin['headers']);

        $this->locate($admin['headers'], $reader['id'], 'tool', $retiredTool)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->locate($admin['headers'], $reader['id'], 'tool', $this->ids->next()->value)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->locate($admin['headers'], $reader['id'], 'area', $toolId)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->locate($admin['headers'], $reader['id'], 'room', $toolId)->assertStatus(400);
        $this->callOperation('PUT', '/api/v1/hardware/'.$reader['id'].'/location', ['type' => 'tool', 'id' => $toolId, 'note' => 'x'], $admin['headers'])->assertStatus(400);
        $this->reauthentications->given = false;
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('DELETE', '/api/v1/hardware/'.$reader['id'].'/location', headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperation('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(404);
    }

    public function test_a_ninth_piece_at_one_place_is_refused(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        foreach (range(1, 8) as $piece) {
            $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$piece.' '.$toolId, 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $toolId]], $admin['headers'])->assertStatus(201);
        }
        $ninth = $this->addReader($admin['headers']);

        $this->assertAnswersAsDeclared($this->locate($admin['headers'], $ninth['id'], 'tool', $toolId)->assertStatus(422)->assertJsonPath('error.code', 'locationFull'));
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader nine', 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $toolId]], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'locationFull');
        $read = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
        $this->assertCount(8, (array) $read->json('hardware'));
    }

    public function test_a_tools_read_carries_its_hardware_and_a_row_and_a_caller_who_may_not_see_hardware_do_not(): void
    {
        $admin = $this->manager();
        $areaId = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $areaId);
        $reader = $this->addReader($admin['headers'], 'Reader at '.$toolId);
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);
        $toolsOnly = $this->makeKey($this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::View])['headers'], ['access.tool.view']);

        $read = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([$reader['id'], 'notSetUp'], [$read->json('hardware.0.id'), $read->json('hardware.0.state')]);
        $row = $this->callOperation('GET', '/api/v1/tools?areaId='.$areaId, headers: $admin['headers'])->assertStatus(200);
        $this->assertArrayNotHasKey('hardware', (array) $row->json('items.0'), 'A row leaves it out.');
        $byKey = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $this->withKey($toolsOnly['key']))->assertStatus(200);
        $this->assertSame($toolId, $byKey->json('id'));
        $this->assertArrayNotHasKey('hardware', (array) $byKey->json(), 'Left out for a caller who may not see hardware.');
    }

    /**
     * The row key of a piece of hardware.
     *
     * @param  string  $publicId  The piece's id.
     */
    private function pieceKey(string $publicId): int
    {
        return (int) $this->stored(Hardware::class)->where('public_id', $publicId)->value('id');
    }
}
