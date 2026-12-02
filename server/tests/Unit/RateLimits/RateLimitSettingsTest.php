<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\DeclaredDefaultSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Settings\SettingChecks;
use Tests\TestCase;

/**
 * Every number of a limit is a setting with a default, declared by the part's service provider
 * (docs/design.md SEC-7, SEC-28): one for each class's sources and one more for each class counted by
 * target, one for each class's failures a minute, and the number at which each type of security event
 * reaches a person.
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

    public function test_every_type_of_security_event_has_a_number_at_which_it_reaches_a_person_and_a_key_on_a_new_address_reaches_one_at_once(): void
    {
        $settings = $this->app->make(DeclaredDefaultSettings::class);

        foreach (SecurityEventType::cases() as $type) {
            $this->assertGreaterThan(0, $settings->integer(RateLimitSettings::alertAt($type)), $type->value);
        }
        $this->assertSame(1, $settings->integer(RateLimitSettings::alertAt(SecurityEventType::KeyNewAddress)));
        $this->assertSame('securityAlertAtPermissionRefused', RateLimitSettings::alertAt(SecurityEventType::PermissionRefused));
        $this->assertSame(RateLimitSettings::DEFAULT_SECURITY_ALERT_HOURS, $settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS));
    }

    public function test_every_class_has_a_failure_setting_with_its_default_checked_from_1_to_1000(): void
    {
        $settings = $this->app->make(DeclaredDefaultSettings::class);
        $checks = $this->app->make(SettingChecks::class);
        $defaults = ['publicReading' => 30, 'publicWriting' => 20, 'signIn' => 20, 'signInStep' => 20, 'checkout' => 10, 'signedInMember' => 20,
            'admin' => 30, 'integration' => 60, 'accessCheck' => 40, 'incomingNotification' => 10, 'classScheduling' => 10,
            'checkIn' => 40, 'eventWalkInCode' => 5, 'feedbackReport' => 5, 'registrationMessage' => 5];

        foreach (RateLimitClass::cases() as $class) {
            $name = RateLimitSettings::failuresPerMinute($class);
            $this->assertSame('rateLimit'.ucfirst($class->value).'FailuresPerMinute', $name);
            $this->assertSame($defaults[$class->value], $settings->integer($name), $class->value);
            $this->assertNull($checks->problem($name, 1), $class->value);
            $this->assertNull($checks->problem($name, 1000), $class->value);
            $this->assertSame('This setting is a whole number from 1 to 1000.', $checks->problem($name, 0), $class->value);
            $this->assertSame('This setting is a whole number from 1 to 1000.', $checks->problem($name, 1001), $class->value);
        }
        $this->assertCount(count(RateLimitClass::cases()), $defaults);
    }

    public function test_reaching_a_failure_limit_alerts_at_1_and_may_be_set_to_nothing_else(): void
    {
        $name = RateLimitSettings::alertAt(SecurityEventType::FailureLimitReached);
        $checks = $this->app->make(SettingChecks::class);

        $this->assertSame(1, $this->app->make(DeclaredDefaultSettings::class)->integer($name));
        $this->assertNull($checks->problem($name, 1));
        $this->assertNotNull($checks->problem($name, 2));
    }
}
