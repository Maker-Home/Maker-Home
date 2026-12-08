<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Violations\Violation;
use App\Support\Permissions\HoldingLimit;
use App\Support\Violations\ViolationPlace;

/**
 * A steward's reach (docs/design.md VIO-9, PRM-5): a holding of the violations' view, create and edit limited to
 * an area reaches the violations whose place is under it, an area inside it or a tool of it, records only there,
 * and reaches none that names no place.
 */
final class ViolationStewardTest extends ViolationsTestCase
{
    public function test_a_steward_reads_lists_and_records_only_under_their_area(): void
    {
        $shop = $this->area();
        $room = $this->area($shop);
        $elsewhere = $this->area();
        $tool = $this->tool($room);
        $person = $this->person();
        $type = $this->violationType();
        $atTool = $this->violationOf($person, $type, 1, new ViolationPlace(tool: $tool));
        $inRoom = $this->violationOf($person, $type, 2, new ViolationPlace(area: $room));
        $outside = $this->violationOf($person, $type, 3, new ViolationPlace(area: $elsewhere));
        $nowhere = $this->violationOf($person, $type, 4);
        $other = $this->person();
        $atThreshold = $this->violationOf($other, $this->violationType(3, 365), 5, new ViolationPlace(area: $room));
        [$steward, $headers] = $this->steward($shop);

        $this->assertSame([$atTool->public_id, $inRoom->public_id], array_column((array) $this->callOperation('GET', $this->violationsOf($person), headers: $headers)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([$atTool->public_id, $inRoom->public_id], array_column((array) $this->callOperation('GET', '/api/v1/violations?personId='.$person->public_id, headers: $headers)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/violations/'.$inRoom->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('happened', 'Left the lathe running unattended.');
        foreach ([$outside, $nowhere] as $unreached) {
            $this->callOperation('GET', '/api/v1/violations/'.$unreached->public_id, headers: $headers)->assertStatus(403)->assertJsonPath('error.permission', 'members.violation.view');
            $this->callOperationFromRead('PATCH', '/api/v1/violations/'.$unreached->public_id, ['happened' => 'Not theirs.'], $headers)->assertStatus(403);
        }

        $this->assertSame([$atThreshold->public_id], array_column((array) $this->callOperation('GET', '/api/v1/violations?atThreshold=true&personId='.$other->public_id, headers: $this->signedIn($this->staff(self::RECORDER)))->json('items'), 'id'));
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/violations?atThreshold=true&personId='.$other->public_id, headers: $headers)->assertStatus(200)->json('items'), 'A tally reads every violation of the person, so a limited caller is given none by it.');
        $this->callOperation('POST', $this->violationsOf($person), $this->body($type, ['toolId' => $tool->public_id]), $headers)->assertStatus(201)->assertJsonPath('tool.id', $tool->public_id);
        $this->callOperation('POST', $this->violationsOf($person), $this->body($type, ['areaId' => $elsewhere->public_id]), $headers)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->violationsOf($person), $this->body($type), $headers)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/violations/'.$inRoom->public_id, ['areaId' => $elsewhere->public_id], $headers)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame(1, $this->stored(Violation::class)->where('person_id', $person->id)->where('recorded_by_person_id', $steward->id)->count());
        $this->assertSame($room->id, $this->stored(Violation::class)->whereKey($inRoom->id)->value('area_id'));
    }

    public function test_a_steward_is_given_none_of_a_persons_violations_outside_their_area(): void
    {
        $person = $this->person();
        $this->violationOf($person, $this->violationType(), 1, new ViolationPlace(area: $this->area()));
        [, $headers] = $this->steward($this->area());

        $this->assertSame([], (array) $this->callOperation('GET', $this->violationsOf($person), headers: $headers)->assertStatus(200)->json('items'));
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/violations?personId='.$person->public_id, headers: $headers)->assertStatus(200)->json('items'));
    }

    /**
     * A steward who sees people, holding the violations' view, create and edit limited to an area.
     *
     * @param  Area  $area  The area.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function steward(Area $area): array
    {
        $steward = $this->staff([Permission::MembersPersonView, Permission::MembersViolationTypeView]);
        $this->asSomeone(fn (): mixed => $this->grantPermissions($steward, [Permission::MembersViolationView, Permission::MembersViolationCreate, Permission::MembersViolationEdit], new HoldingLimit(HoldingLimitType::Area, $area->public_id)));

        return [$steward, $this->signedIn($steward)];
    }
}
