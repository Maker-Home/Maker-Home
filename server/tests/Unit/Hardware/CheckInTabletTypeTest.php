<?php

declare(strict_types=1);

namespace Tests\Unit\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\Api\TokenChoice;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\Permissions\KeyHolding;
use PHPUnit\Framework\TestCase;

/**
 * The check-in tablet's type (docs/design.md HW-2, HW-3, HW-11, HW-12, SEC-60): its own permissions are checking
 * in, finding a registration and the two signature requests, in that order, never the roster or taking attendance; it is located at an
 * area or nowhere, and its preset gives its key those two, a pace of 60 seconds and the building's network;
 * making a signature request is of the events area and given by a role, reads personal data and is held through no
 * relationship, so no instructor holds it and pointing does not narrow it; it is the one type pointed at an
 * event; a key tied to a tablet holds what it was given and keeps its hardware's type, which says the
 * permission function holds what an instructor holds over a class to one event; and a key's holding says
 * where it holds what it holds.
 */
final class CheckInTabletTypeTest extends TestCase
{
    public function test_its_shape_is_checking_in_and_making_a_signature_request(): void
    {
        $type = HardwareType::CheckInTablet;
        $both = [Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsSignatureRequestCreate];

        $this->assertSame($both, $type->permissions());
        $this->assertNotContains(Permission::EventsEventRosterView, $type->permissions());
        $this->assertNotContains(Permission::EventsEventAttendanceEdit, $type->permissions());
        $this->assertSame([HardwareLocationType::Area], $type->locationTypes());
        $this->assertSame($both, $type->preset()->permissions);
        $this->assertSame(60, $type->preset()->heartbeatIntervalSeconds);
        $this->assertTrue($type->preset()->allowedNetworks->buildingNetwork);
        $this->assertFalse($type->holdsLatch());
    }

    public function test_making_a_signature_request_is_of_the_events_area_given_by_a_role_and_held_through_no_relationship(): void
    {
        $permission = Permission::EventsSignatureRequestCreate;

        $this->assertSame('events.signatureRequest.create', $permission->value);
        $this->assertSame([Area::Events, true, []], [$permission->area(), $permission->roleMayHold(), TokenChoice::builtInRelationshipsOf($permission)]);
        $this->assertTrue($permission->readsPersonalData());
        $this->assertSame([false, false, []], [$permission->heldInGoodStanding(), $permission->givenOnlyWithinLimit(), $permission->mayBeLimitedTo()]);
        $this->assertSame('Make a tablet\'s signature request', $permission->words());
        $this->assertStringStartsWith('Make a signature request for the person who shows a badge or a class pass at a check-in tablet', $permission->meaning());
        $this->assertNotContains(Permission::EventsSignatureRequestCreate, HardwareType::Reader->givenAtMaking());
        $this->assertContains(Permission::EventsSignatureRequestCreate, HardwareType::WallDisplay->givenAtMaking(), 'A wall display is given it for its Sign an agreement screen, and holds it only while that is its screen (HW-9).');
    }

    public function test_the_tablet_alone_is_pointed_at_an_event(): void
    {
        $pointed = array_values(array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->pointsAtAnEvent()));

        $this->assertSame([HardwareType::CheckInTablet], $pointed);
    }

    public function test_a_tablets_key_holds_what_it_was_given_and_keeps_its_type(): void
    {
        $given = [Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsSignatureRequestCreate, Permission::EventsEventRosterView];

        $working = KeyStanding::of(IntegrationKeyState::Working, IntegrationKeyType::General, $given, null, HardwareType::CheckInTablet);
        $revoked = KeyStanding::of(IntegrationKeyState::Revoked, IntegrationKeyType::General, $given, null, HardwareType::CheckInTablet);

        $this->assertSame($given, $working->held);
        $this->assertSame(HardwareType::CheckInTablet, $working->hardwareType);
        $this->assertSame([], $revoked->held);
    }

    public function test_a_holding_says_where_it_holds(): void
    {
        $everywhere = KeyHolding::everyRecord([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd]);
        $atOne = KeyHolding::atOneEvent([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView], 7);
        $idle = KeyHolding::atOneEvent([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView], null);

        $this->assertSame([true, null], [$everywhere->everyRecord, $everywhere->eventKey]);
        $this->assertSame([false, 7], [$atOne->everyRecord, $atOne->eventKey]);
        $this->assertSame([false, null], [$idle->everyRecord, $idle->eventKey]);
    }
}
