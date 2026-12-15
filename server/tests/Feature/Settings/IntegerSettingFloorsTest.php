<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\SettingType;
use App\Services\Database\DiskGuard;
use App\Support\Billing\BillingSettings;
use App\Support\Memberships\MembershipSettings;
use App\Support\Notifications\TextSettings;
use App\Support\Programs\ProgramSettings;
use App\Support\Referrals\ReferralSettings;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\WaitlistSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Tests\TestCase;

/**
 * Every whole-number setting has a floor its part registered beside its declaration (docs/design.md
 * OPS-16): a size, a limit, a count of days or seconds that the part cannot work with is refused before it
 * is stored, so one mistaken setSetting cannot take the server out with no way back through the API.
 */
final class IntegerSettingFloorsTest extends TestCase
{
    /** The whole-number settings for which nothing, 0, is a value the part works with: the first decent hour of texts, and the hour billing starts, may be midnight; a session's full refund may last until it starts, and nothing may be given back after it, its registration may close when it starts, and a person may switch pricing level until it starts; a seat that opens may be for its waiting list alone for no time at all; and a program may need more instructors only once it has none active; who counts as new for a referral may be only a person no membership ever covered. */
    private const array ZERO_WORKS = [DiskGuard::MARGIN_SETTING, TextSettings::DECENT_FROM, BillingSettings::CHARGE_FROM_HOUR, SessionTermsSettings::CANCEL_HOURS_BEFORE, SessionTermsSettings::CANCELLATION_FEE_PERCENT, SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE, SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE, WaitlistSettings::WINDOW_MINUTES, ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, ReferralSettings::NEW_AFTER_DAYS, MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS, RegistrationSettings::PREREQUISITE_WINDOW_HOURS];

    /** The whole-number settings for which -1 is a value the part works with: a setting holds no null, so the hours until which a person switches pricing level hold -1 where no switching is allowed. */
    private const array NONE_WORKS = [SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE];

    public function test_every_declared_whole_number_refuses_what_its_part_cannot_work_with(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $unguarded = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            if ($declaration->type !== SettingType::Integer) {
                continue;
            }
            $this->assertNull($checks->problem($name, $declaration->default), "The default of {$name} passes its own check.");
            if ($checks->problem($name, in_array($name, self::NONE_WORKS, true) ? -2 : -1) === null) {
                $unguarded[] = "{$name} takes -1";
            }
            if (! in_array($name, self::ZERO_WORKS, true) && $checks->problem($name, 0) === null) {
                $unguarded[] = "{$name} takes 0";
            }
        }

        $this->assertSame([], $unguarded, 'Each part registers a floor with SettingChecks beside its declaration.');
    }

    public function test_a_floor_refuses_below_it_and_takes_it(): void
    {
        $check = SettingChecks::atLeast(1);

        $this->assertNull($check(1));
        $this->assertSame('This setting is a whole number of at least 1.', $check(0));
        $this->assertNotNull($check(-1));
    }

    public function test_a_range_refuses_outside_it_and_takes_its_ends(): void
    {
        $check = SettingChecks::between(1, 50);

        $this->assertNull($check(1));
        $this->assertNull($check(50));
        $this->assertSame('This setting is a whole number from 1 to 50.', $check(51));
        $this->assertNotNull($check(0));
    }
}
