<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Money;
use App\ApiClient\PlanTerm;
use App\ApiClient\Standing;
use App\Support\Admin\MembershipWords;
use PHPUnit\Framework\TestCase;

final class MembershipWordsTest extends TestCase
{
    public function test_a_price_says_what_it_costs_and_how_often_in_whole_units(): void
    {
        $this->assertSame('$25.00 a month', MembershipWords::price(new Money(2500, 'USD'), PlanTerm::Monthly));
        $this->assertSame('$300.00 a year', MembershipWords::price(new Money(30000, 'USD'), PlanTerm::Yearly));
        $this->assertSame('2,500 JPY a month', MembershipWords::price(new Money(2500, 'JPY'), PlanTerm::Monthly));
        $this->assertSame('€9.50 a term', MembershipWords::price(new Money(950, 'EUR'), 'fortnightly'), 'A term this client does not know is still a price.');
        $this->assertSame('-$4.05', MembershipWords::money(new Money(-405, 'usd')));
        $this->assertSame('12.500 KWD', MembershipWords::money(new Money(12500, 'KWD')));
    }

    public function test_a_day_reads_as_a_day_and_anything_else_as_given(): void
    {
        $day = (new \DateTimeImmutable('today'))->modify('+3 days');
        $this->assertSame($day->format('j M Y'), MembershipWords::day($day->format('Y-m-d')));
        $this->assertMatchesRegularExpression('/^\d{1,2} [A-Z][a-z]{2} \d{4}$/', MembershipWords::day($day->format('Y-m-d')));
        $this->assertSame('—', MembershipWords::day(null));
        $this->assertSame('No end date', MembershipWords::day(null, 'No end date'));
        $notADay = $day->format('Y').'-02-30';
        $this->assertSame($notADay, MembershipWords::day($notADay), 'A day that is not one is shown as given, never moved.');
    }

    public function test_how_a_plan_renews_and_how_many_it_covers(): void
    {
        $this->assertSame('Every month', MembershipWords::renews(PlanTerm::Monthly));
        $this->assertSame('Every year', MembershipWords::renews(PlanTerm::Yearly));
        $this->assertSame('Every quarter', MembershipWords::renews('everyQuarter'));
        $this->assertSame('1 person', MembershipWords::covers(1));
        $this->assertSame('4 people', MembershipWords::covers(4));
    }

    public function test_a_grace_period_is_told_in_days_and_in_hours_where_it_is_not_whole_days(): void
    {
        $this->assertSame('None', MembershipWords::grace(0));
        $this->assertSame('1 day', MembershipWords::grace(86400));
        $this->assertSame('14 days', MembershipWords::grace(14 * 86400));
        $this->assertSame('1 day 12 hours', MembershipWords::grace(36 * 3600));
        $this->assertSame('5 hours', MembershipWords::grace(5 * 3600));
        $this->assertSame('1 hour', MembershipWords::grace(3600));
        $this->assertSame('Under an hour', MembershipWords::grace(60));
    }

    public function test_who_can_join_and_a_standing_with_its_colour(): void
    {
        $this->assertSame('Anyone', MembershipWords::soldTo(true));
        $this->assertSame('Assigned by an admin', MembershipWords::soldTo(false));
        $this->assertSame(['Good standing', 'badge bg-success-lt'], [MembershipWords::standing(Standing::Good), MembershipWords::standingBadge(Standing::Good)]);
        $this->assertSame(['Payment late (grace period)', 'badge bg-warning-lt'], [MembershipWords::standing(Standing::Grace), MembershipWords::standingBadge(Standing::Grace)]);
        $this->assertSame(['Not started', 'badge bg-warning-lt'], [MembershipWords::standing(Standing::Pending), MembershipWords::standingBadge(Standing::Pending)]);
        $this->assertSame(['Lapsed', 'badge bg-danger-lt'], [MembershipWords::standing(Standing::Lapsed), MembershipWords::standingBadge(Standing::Lapsed)]);
        $this->assertSame(['Ended', 'badge bg-secondary-lt'], [MembershipWords::standing(Standing::Ended), MembershipWords::standingBadge(Standing::Ended)]);
        $this->assertSame(['On hold', 'badge bg-secondary-lt'], [MembershipWords::standing('onHold'), MembershipWords::standingBadge('onHold')]);
    }
}
