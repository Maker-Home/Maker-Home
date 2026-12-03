<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Enums\SettingType;
use App\Support\SignIn\SignInSettings;
use PHPUnit\Framework\TestCase;

/**
 * The sign-in part's settings (docs/design.md SEC-21, API-18, SEC-59, R27, R52): each a number of
 * seconds, with a default its own check passes and a floor below which it is refused.
 */
final class SignInSettingsTest extends TestCase
{
    public function test_every_setting_is_a_whole_number_whose_default_its_check_passes(): void
    {
        $checks = SignInSettings::checks();
        $names = [];
        foreach (SignInSettings::declarations() as $declaration) {
            $names[] = $declaration->name;
            $this->assertSame(SettingType::Integer, $declaration->type);
            $this->assertFalse($declaration->secret);
            $this->assertArrayHasKey($declaration->name, $checks);
            $this->assertNull($checks[$declaration->name]($declaration->default), "{$declaration->name}'s default passes its check.");
        }

        $this->assertSame(array_keys($checks), $names);
        $this->assertCount(9, array_unique($names));
        $this->assertNotContains('rateLimitTokenAddressPerClientPerMinute', $names, 'The token address is counted by the numbers of the sign-in class (R109).');
    }

    public function test_the_defaults_say_what_the_design_says(): void
    {
        $defaults = [];
        foreach (SignInSettings::declarations() as $declaration) {
            $defaults[$declaration->name] = $declaration->default;
        }

        $this->assertSame(30 * 86_400, $defaults[SignInSettings::ROLE_POWERS_SECONDS], 'Thirty days after the second factor (R27).');
        $this->assertSame(72 * 3600, $defaults[SignInSettings::ROLE_POWERS_IDLE_SECONDS], 'Seventy-two hours idle (R27).');
        $this->assertSame(365 * 86_400, $defaults[SignInSettings::IDLE_SECONDS], 'A sign-in session lasts a year without use, so a person in use stays signed in (SEC-21).');
        $this->assertSame(10 * 365 * 86_400, $defaults[SignInSettings::GREATEST_AGE_SECONDS], 'Ten years: in practice only disuse ends a session (SEC-21).');
        $this->assertSame(3600, $defaults[SignInSettings::REAUTHENTICATION_SECONDS], 'A reauthentication stands for an hour (R423).');
        $this->assertSame(300, $defaults[SignInSettings::ONE_CALL_REAUTHENTICATION_SECONDS], 'A reauthentication for one call is used within minutes and never stands (R424).');
        $this->assertGreaterThan($defaults[SignInSettings::TOKEN_SECONDS], $defaults[SignInSettings::IDLE_SECONDS], 'A renewal value outlives the token it renews.');
        $this->assertGreaterThanOrEqual($defaults[SignInSettings::IDLE_SECONDS], $defaults[SignInSettings::GREATEST_AGE_SECONDS]);
    }

    public function test_a_value_under_a_settings_floor_is_refused(): void
    {
        $checks = SignInSettings::checks();

        $this->assertIsString($checks[SignInSettings::TOKEN_SECONDS](0));
        $this->assertIsString($checks[SignInSettings::REAUTHENTICATION_SECONDS]('300'));
        $this->assertNull($checks[SignInSettings::REAUTHENTICATION_SECONDS](300));
    }
}
