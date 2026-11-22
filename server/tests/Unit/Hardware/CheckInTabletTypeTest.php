<?php

declare(strict_types=1);

namespace Tests\Unit\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\Permissions\KeyHolding;
use PHPUnit\Framework\TestCase;

/**
 * The check-in tablet's type (docs/design.md HW-2, HW-3, HW-11, SEC-60): its own permission is checking in
 * alone, never the roster or taking attendance; it is located at an area or nowhere, and its preset gives
 * its key checking in, a pace of 60 seconds and the building's network; it is the one type pointed at an
 * event; a key tied to a tablet holds what it was given and keeps its hardware's type, which says the
 * permission function holds it to one event; and a key's holding says where it holds what it holds.
 */
final class CheckInTabletTypeTest extends TestCase
{
    public function test_its_shape_is_checking_in_alone(): void
    {
        $type = HardwareType::CheckInTablet;

        $this->assertSame([Permission::EventsCheckInMake], $type->permissions());
        $this->assertNotContains(Permission::EventsRosterView, $type->permissions());
        $this->assertNotContains(Permission::EventsAttendanceTake, $type->permissions());
        $this->assertSame([HardwareLocationType::Area], $type->locationTypes());
        $this->assertSame([Permission::EventsCheckInMake], $type->preset()->permissions);
        $this->assertSame(60, $type->preset()->heartbeatIntervalSeconds);
        $this->assertTrue($type->preset()->allowedNetworks->buildingNetwork);
        $this->assertFalse($type->asksTheAccessCheck());
    }

    public function test_the_tablet_alone_is_pointed_at_an_event(): void
    {
        $pointed = array_values(array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->pointsAtAnEvent()));

        $this->assertSame([HardwareType::CheckInTablet], $pointed);
    }

    public function test_a_tablets_key_holds_what_it_was_given_and_keeps_its_type(): void
    {
        $given = [Permission::EventsCheckInMake, Permission::EventsRosterView];

        $working = KeyStanding::of(IntegrationKeyState::Working, IntegrationKeyType::General, $given, null, HardwareType::CheckInTablet);
        $revoked = KeyStanding::of(IntegrationKeyState::Revoked, IntegrationKeyType::General, $given, null, HardwareType::CheckInTablet);

        $this->assertSame($given, $working->held);
        $this->assertSame(HardwareType::CheckInTablet, $working->hardwareType);
        $this->assertSame([], $revoked->held);
    }

    public function test_a_holding_says_where_it_holds(): void
    {
        $everywhere = KeyHolding::everyRecord([Permission::AccessCheckStart]);
        $atOne = KeyHolding::atOneEvent([Permission::EventsCheckInMake], 7);
        $idle = KeyHolding::atOneEvent([Permission::EventsCheckInMake], null);

        $this->assertSame([true, null], [$everywhere->everyRecord, $everywhere->eventKey]);
        $this->assertSame([false, 7], [$atOne->everyRecord, $atOne->eventKey]);
        $this->assertSame([false, null], [$idle->everyRecord, $idle->eventKey]);
    }
}
