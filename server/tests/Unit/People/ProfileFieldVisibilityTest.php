<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use PHPUnit\Framework\TestCase;

/**
 * Who sees a value of a field the organization defines is one of three of the catalogue's visibility
 * classes, and a value only admins see is never offered in the directory (docs/design.md MEM-13, DIR-1).
 */
final class ProfileFieldVisibilityTest extends TestCase
{
    public function test_each_value_is_seen_in_its_own_class_of_the_catalogue(): void
    {
        $this->assertSame(
            [VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Admin],
            array_map(static fn (ProfileFieldVisibility $visibility): VisibilityClass => $visibility->visibilityClass(), ProfileFieldVisibility::cases()),
        );
    }

    public function test_only_a_value_admins_keep_is_never_offered_in_the_directory(): void
    {
        $this->assertTrue(ProfileFieldVisibility::Name->mayBeShownInWebsiteDirectory());
        $this->assertTrue(ProfileFieldVisibility::Profile->mayBeShownInWebsiteDirectory());
        $this->assertFalse(ProfileFieldVisibility::Admin->mayBeShownInWebsiteDirectory());
    }
}
