<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\DeclaredDefaultSettings;
use App\Support\RateLimits\RateLimitSettings;
use Tests\TestCase;

/**
 * Every number of a limit is a setting with a default, declared by the part's service provider
 * (docs/design.md SEC-7): one for each class's sources and one more for each class counted by target.
 */
final class RateLimitSettingsTest extends TestCase
{
    public function test_every_class_has_a_setting_for_its_sources_and_a_class_counted_by_target_one_for_its_targets(): void
    {
        $settings = $this->app->make(DeclaredDefaultSettings::class);

        foreach (RateLimitClass::cases() as $class) {
            $this->assertGreaterThan(0, $settings->integer(RateLimitSettings::perSource($class)), $class->value);
            $byTarget = in_array(CountedBy::Target, $class->countedBy(), true);
            $this->assertSame($byTarget, $settings->has(RateLimitSettings::perTarget($class)), $class->value);
            if ($byTarget) {
                $this->assertGreaterThan(0, $settings->integer(RateLimitSettings::perTarget($class)), $class->value);
            }
        }
        $this->assertSame('rateLimitSignedInMemberPerMinute', RateLimitSettings::perSource(RateLimitClass::SignedInMember));
        $this->assertSame(RateLimitSettings::DEFAULT_SECURITY_EVENT_KEEP_DAYS, $settings->integer(RateLimitSettings::SECURITY_EVENT_KEEP_DAYS));
    }
}
