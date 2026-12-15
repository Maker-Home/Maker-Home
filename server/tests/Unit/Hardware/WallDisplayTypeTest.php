<?php

declare(strict_types=1);

namespace Tests\Unit\Hardware;

use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\Hardware\Screen;
use App\Support\IntegrationKeys\KeyStatus;
use PHPUnit\Framework\TestCase;

/**
 * The wall display's type and its layouts (docs/design.md HW-2, HW-3, HW-9, HW-14, SEC-67): it holds no
 * permission of its own, is located at a tool, an area or nowhere, and its preset gives its key every
 * layout's permissions, a pace of 60 seconds and the building's network; it states four layouts and no other
 * type states any; what its key may hold is its own together with the permissions of the layout set, where
 * the layout is one of its own, and nothing more for an empty layout or another name; a key tied to it
 * holds of what it was given only its screen's, whatever more it was given, while a key tied to a type that
 * states no layouts holds what it was given; and a screen for a type that states its layouts is one of them
 * or empty, with no words.
 */
final class WallDisplayTypeTest extends TestCase
{
    public function test_it_holds_nothing_of_its_own_and_states_four_layouts(): void
    {
        $type = HardwareType::WallDisplay;

        $this->assertSame([], $type->permissions());
        $this->assertSame([HardwareLocationType::Tool, HardwareLocationType::Area], $type->locationTypes());
        $this->assertSame([[Permission::AccessPresenceView, Permission::EventsSignatureRequestCreate], 60, true, []], [$type->preset()->permissions, $type->preset()->heartbeatIntervalSeconds, $type->preset()->allowedNetworks->buildingNetwork, $type->preset()->allowedNetworks->ranges]);
        $this->assertSame([false, false], [$type->hasLatch(), $type->isPointedAtSession()]);
        $this->assertSame([HardwareLayout::WhosHere, HardwareLayout::UpcomingSessions, HardwareLayout::WhosHereAndUpcomingSessions, HardwareLayout::SignAgreement], $type->layouts());
        $this->assertSame([Permission::AccessPresenceView], HardwareLayout::WhosHere->permissions());
        $this->assertSame([], HardwareLayout::UpcomingSessions->permissions());
        $this->assertSame([Permission::AccessPresenceView], HardwareLayout::WhosHereAndUpcomingSessions->permissions());
        $this->assertSame([Permission::EventsSignatureRequestCreate], HardwareLayout::SignAgreement->permissions());
        $this->assertSame([HardwareType::WallDisplay], array_values(array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->layouts() !== null && $type->layouts() !== [])));
    }

    public function test_its_shape_follows_its_layout_and_a_type_that_states_none_keeps_its_own(): void
    {
        $this->assertSame([Permission::AccessPresenceView], HardwareType::WallDisplay->shapeShowing('whosHere'));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('upcomingSessions'));
        $this->assertSame([Permission::EventsSignatureRequestCreate], HardwareType::WallDisplay->shapeShowing('signAgreement'));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing(''));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('WhosHere'), 'A name in another case is not the layout.');
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('welcome'));
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd], HardwareType::Reader->shapeShowing('whosHere'), 'A reader states no layout, so a screen named as one gives it nothing.');
        $this->assertSame([Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsSignatureRequestCreate], HardwareType::CheckInTablet->shapeShowing('whosHere'));
    }

    public function test_its_key_is_given_every_layouts_permissions_and_holds_its_screens_alone(): void
    {
        $given = HardwareType::WallDisplay->givenAtMaking();
        $status = static fn (string $layout, IntegrationKeyState $state = IntegrationKeyState::Working): KeyStatus => KeyStatus::of($state, IntegrationKeyType::General, $given, null, HardwareType::WallDisplay, $layout);

        $this->assertSame([Permission::AccessPresenceView, Permission::EventsSignatureRequestCreate], $given);
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd], HardwareType::Reader->givenAtMaking());
        $this->assertSame([Permission::AccessPresenceView], $status('whosHere')->granted);
        $this->assertSame([], $status('upcomingSessions')->granted);
        $this->assertSame([Permission::EventsSignatureRequestCreate], $status('signAgreement')->granted);
        $this->assertSame([], $status('')->granted);
        $this->assertSame([], $status('whosHere', IntegrationKeyState::Revoked)->granted);
        $this->assertSame([], KeyStatus::of(IntegrationKeyState::Working, IntegrationKeyType::General, [], null, HardwareType::WallDisplay, 'whosHere')->granted, 'A key holds nothing it was not given.');
    }

    public function test_a_key_tied_to_it_given_more_holds_its_screens_alone_and_a_readers_holds_what_it_was_given(): void
    {
        $more = [Permission::AccessPresenceView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::AccessAccessCheck, Permission::AccessToolSessionEnd];

        $this->assertSame([Permission::AccessPresenceView], KeyStatus::of(IntegrationKeyState::Working, IntegrationKeyType::General, $more, null, HardwareType::WallDisplay, 'whosHere')->granted);
        $this->assertSame($more, KeyStatus::of(IntegrationKeyState::Working, IntegrationKeyType::General, $more, null, HardwareType::Reader)->granted, 'A reader states no layouts, so its key holds what it was given.');
        $this->assertSame($more, KeyStatus::of(IntegrationKeyState::Working, IntegrationKeyType::General, $more, null)->granted, 'A key tied to nothing holds what it was given.');
    }

    public function test_a_screen_for_a_type_that_states_its_layouts_is_one_of_them_or_empty_with_no_words(): void
    {
        $layouts = HardwareType::WallDisplay->layouts();

        foreach (['whosHere', 'upcomingSessions', ''] as $layout) {
            $this->assertSame([], Screen::faults($layout, [], $layouts), $layout);
        }
        $this->assertSame(['layout' => Screen::NOT_ONE_OF_THE_TYPES], Screen::faults('welcome', [], $layouts));
        $this->assertSame(['values' => Screen::TAKES_NO_WORDS], Screen::faults('whosHere', ['heading' => 'Welcome'], $layouts));
        $this->assertSame([], Screen::faults('welcome', ['heading' => 'Welcome']), 'A type that states none keeps any name and words.');
    }
}
