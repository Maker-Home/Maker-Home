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
use App\Support\IntegrationKeys\KeyStanding;
use PHPUnit\Framework\TestCase;

/**
 * The wall display's type and its layouts (docs/design.md HW-2, HW-9, HW-14, SEC-67): it holds no
 * permission of its own, is located at a tool, an area or nowhere, called every 60 seconds and held to the
 * building's network; it states two layouts and no other type states any; its shape is its own together
 * with the permissions of the layout set, where the layout is one of its own, and nothing more for an
 * empty layout or another name; its key is given every layout's permissions when it is made and holds of
 * them only its screen's; and a screen for a type that states its layouts is one of them or empty, with no
 * words.
 */
final class WallDisplayTypeTest extends TestCase
{
    public function test_it_holds_nothing_of_its_own_and_states_two_layouts(): void
    {
        $type = HardwareType::WallDisplay;

        $this->assertSame([], $type->permissions());
        $this->assertSame([HardwareLocationType::Tool, HardwareLocationType::Area], $type->locationTypes());
        $this->assertSame([60, true, false, false], [$type->heartbeatIntervalSeconds(), $type->buildingNetworkOnly(), $type->asksTheAccessCheck(), $type->pointsAtAnEvent()]);
        $this->assertSame([HardwareLayout::WhosHere, HardwareLayout::UpcomingEvents], $type->layouts());
        $this->assertSame([Permission::AccessPresenceView], HardwareLayout::WhosHere->permissions());
        $this->assertSame([], HardwareLayout::UpcomingEvents->permissions());
        $this->assertSame([HardwareType::WallDisplay], array_values(array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->layouts() !== null)));
    }

    public function test_its_shape_follows_its_layout_and_a_type_that_states_none_keeps_its_own(): void
    {
        $this->assertSame([Permission::AccessPresenceView], HardwareType::WallDisplay->shapeShowing('whosHere'));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('upcomingEvents'));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing(''));
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('WhosHere'), 'A name in another case is not the layout.');
        $this->assertSame([], HardwareType::WallDisplay->shapeShowing('welcome'));
        $this->assertSame([Permission::AccessCheckStart], HardwareType::Reader->shapeShowing('whosHere'), 'A reader states no layout, so a screen named as one gives it nothing.');
        $this->assertSame([Permission::EventsCheckInMake], HardwareType::CheckInTablet->shapeShowing('whosHere'));
    }

    public function test_its_key_is_given_every_layouts_permissions_and_holds_its_screens_alone(): void
    {
        $given = HardwareType::WallDisplay->givenAtMaking();
        $standing = static fn (string $layout, IntegrationKeyState $state = IntegrationKeyState::Working): KeyStanding => KeyStanding::of($state, IntegrationKeyType::Hardware, $given, null, HardwareType::WallDisplay, $layout);

        $this->assertSame([Permission::AccessPresenceView], $given);
        $this->assertSame([Permission::AccessCheckStart], HardwareType::Reader->givenAtMaking());
        $this->assertSame([Permission::AccessPresenceView], $standing('whosHere')->held);
        $this->assertSame([], $standing('upcomingEvents')->held);
        $this->assertSame([], $standing('')->held);
        $this->assertSame([], $standing('whosHere', IntegrationKeyState::Revoked)->held);
        $this->assertSame([], KeyStanding::of(IntegrationKeyState::Working, IntegrationKeyType::Hardware, [], null, HardwareType::WallDisplay, 'whosHere')->held, 'A key holds nothing it was not given.');
    }

    public function test_a_screen_for_a_type_that_states_its_layouts_is_one_of_them_or_empty_with_no_words(): void
    {
        $layouts = HardwareType::WallDisplay->layouts();

        foreach (['whosHere', 'upcomingEvents', ''] as $layout) {
            $this->assertSame([], Screen::faults($layout, [], $layouts), $layout);
        }
        $this->assertSame(['layout' => Screen::NOT_ONE_OF_THE_TYPES], Screen::faults('welcome', [], $layouts));
        $this->assertSame(['values' => Screen::TAKES_NO_WORDS], Screen::faults('whosHere', ['heading' => 'Welcome'], $layouts));
        $this->assertSame([], Screen::faults('welcome', ['heading' => 'Welcome']), 'A type that states none keeps any name and words.');
    }
}
