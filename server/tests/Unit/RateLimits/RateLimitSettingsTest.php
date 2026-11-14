<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventKind;
use App\Support\DeclaredDefaultSettings;
use App\Support\RateLimits\RateLimitSettings;
use Tests\TestCase;

/**
 * Every number of a limit is a setting with a default, declared by the part's service provider
 * (docs/design.md SEC-7, SEC-28): one for each class's sources and one more for each class counted by
 * target, and the number at which each kind of security event reaches a person.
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

    public function test_every_kind_of_security_event_has_a_number_at_which_it_reaches_a_person_and_a_key_on_a_new_address_reaches_one_at_once(): void
    {
        $settings = $this->app->make(DeclaredDefaultSettings::class);

        foreach (SecurityEventKind::cases() as $kind) {
            $this->assertGreaterThan(0, $settings->integer(RateLimitSettings::alertAt($kind)), $kind->value);
        }
        $this->assertSame(1, $settings->integer(RateLimitSettings::alertAt(SecurityEventKind::KeyNewAddress)));
        $this->assertSame('securityAlertAtPermissionRefused', RateLimitSettings::alertAt(SecurityEventKind::PermissionRefused));
        $this->assertSame(RateLimitSettings::DEFAULT_SECURITY_ALERT_HOURS, $settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS));
    }
}
