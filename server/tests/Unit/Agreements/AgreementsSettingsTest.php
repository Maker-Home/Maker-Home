<?php

declare(strict_types=1);

namespace Tests\Unit\Agreements;

use App\Enums\Memberships\Standing;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\PaidSpan;
use PHPUnit\Framework\TestCase;

/**
 * The day agreements took effect here is a day that exists or empty, and starts empty (docs/design.md
 * MEM-6, MIG-24); and a standing condition's hold makes pending only a day that would stand good or in
 * grace, never hiding a suspension, an end or a lapse (the plan's decision 44).
 */
final class AgreementsSettingsTest extends TestCase
{
    public function test_the_day_agreements_took_effect_starts_empty_and_takes_only_a_day_that_exists(): void
    {
        $declared = AgreementsSettings::declarations();
        $check = AgreementsSettings::checks()[AgreementsSettings::HOLD_MEMBERSHIPS_FROM];

        $this->assertSame([AgreementsSettings::HOLD_MEMBERSHIPS_FROM, ''], [$declared[0]->name, $declared[0]->default]);
        $this->assertNull($check(''));
        $year = (new \DateTimeImmutable)->format('Y');
        $this->assertNull($check("{$year}-02-28"));
        foreach (["{$year}-02-30", "{$year}-2-1", 'tomorrow', 5, true] as $wrong) {
            $this->assertNotNull($check($wrong), var_export($wrong, true));
        }
    }

    public function test_a_hold_makes_good_and_grace_pending_and_leaves_every_other_standing(): void
    {
        $first = (new \DateTimeImmutable)->format('Y-m-d');
        $day = static fn (int $days): string => MembershipFacts::addDays($first, $days);
        $facts = new MembershipFacts([new PaidSpan($first, $day(30))], [], GracePeriods::always(5), null, null);

        $this->assertSame(Standing::Pending, $facts->standingOn($day(9), false, true));
        $this->assertSame(Standing::Pending, $facts->standingOn($day(32), false, true));
        $this->assertSame(Standing::Good, $facts->standingOn($day(9), false));
        $this->assertSame(Standing::Grace, $facts->standingOn($day(32), false));
        $this->assertSame(Standing::Lapsed, $facts->standingOn($day(60), false, true));
        $this->assertSame(Standing::Pending, $facts->standingOn($day(-1), false, true));
        $this->assertSame(Standing::Suspended, $facts->standingOn($day(9), true, true));
    }
}
