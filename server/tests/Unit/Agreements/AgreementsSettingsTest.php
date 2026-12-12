<?php

declare(strict_types=1);

namespace Tests\Unit\Agreements;

use App\Enums\Memberships\MembershipStatus;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use PHPUnit\Framework\TestCase;

/**
 * The day agreements took effect here is a day that exists or empty, starts empty, and a new day is
 * tomorrow or later, the one stored excepted (docs/design.md MEM-6, MIG-24); and a standing condition's
 * hold makes pending only a day that would stand good or in grace, never hiding a suspension, an end or a
 * lapse (the plan's decision 44).
 */
final class AgreementsSettingsTest extends TestCase
{
    public function test_the_day_agreements_took_effect_starts_empty_and_takes_only_a_day_that_exists(): void
    {
        $declared = AgreementsSettings::declarations();
        $year = (int) (new \DateTimeImmutable)->format('Y');
        $check = AgreementsSettings::checks(static fn (): string => ($year - 1).'-12-31', static fn (): string => '')[AgreementsSettings::HOLD_MEMBERSHIPS_FROM];

        $this->assertSame([AgreementsSettings::HOLD_MEMBERSHIPS_FROM, ''], [$declared[0]->name, $declared[0]->default]);
        $this->assertNull($check(''));
        $this->assertNull($check("{$year}-02-28"));
        foreach (["{$year}-02-30", "{$year}-2-1", 'tomorrow', 5, true] as $wrong) {
            $this->assertNotNull($check($wrong), var_export($wrong, true));
        }
    }

    public function test_a_new_day_is_tomorrow_or_later_and_the_day_stored_may_be_written_again(): void
    {
        $today = (new \DateTimeImmutable)->format('Y-m-d');
        $stored = MembershipDetails::addDays($today, -40);
        $check = AgreementsSettings::checks(static fn (): string => $today, static fn (): string => $stored)[AgreementsSettings::HOLD_MEMBERSHIPS_FROM];

        $this->assertNull($check(MembershipDetails::addDays($today, 1)), 'Tomorrow is taken.');
        $this->assertNull($check(MembershipDetails::addDays($today, 90)));
        $this->assertNull($check($stored), 'The day stored is written again.');
        $this->assertNull($check(''), 'The setting is emptied.');
        foreach ([$today, MembershipDetails::addDays($today, -1), MembershipDetails::addDays($stored, -1), MembershipDetails::addDays($stored, 1)] as $moved) {
            $this->assertNotNull($check($moved), "{$moved} is today or earlier, and not the day stored.");
        }
    }

    public function test_a_hold_makes_good_and_grace_pending_and_leaves_every_other_standing(): void
    {
        $first = (new \DateTimeImmutable)->format('Y-m-d');
        $day = static fn (int $days): string => MembershipDetails::addDays($first, $days);
        $details = new MembershipDetails([new PaidSpan($first, $day(30))], GracePeriods::always(5), null, null);

        $this->assertSame(MembershipStatus::Pending, $details->getStatusOn($day(9), false, true));
        $this->assertSame(MembershipStatus::Pending, $details->getStatusOn($day(32), false, true));
        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($day(9), false));
        $this->assertSame(MembershipStatus::Grace, $details->getStatusOn($day(32), false));
        $this->assertSame(MembershipStatus::Lapsed, $details->getStatusOn($day(60), false, true));
        $this->assertSame(MembershipStatus::Pending, $details->getStatusOn($day(-1), false, true));
        $this->assertSame(MembershipStatus::Suspended, $details->getStatusOn($day(9), true, true));
    }
}
