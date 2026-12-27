<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Membership;
use App\ApiClient\MembershipStatus;
use App\ApiClient\Money;
use App\ApiClient\PersonReference;
use App\ApiClient\PlanTerm;
use App\ApiClient\Reference;
use App\Enums\Tone;
use App\Support\Admin\MembershipWords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;

/**
 * A membership's words for its price, days, renewal, cover, grace period, who can join and its standing, and a first
 * term that waits for a program said where a plan is chosen (MEM-3, MEM-24).
 */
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
        $this->assertSame(['Good standing', Tone::Success], [MembershipWords::standing(MembershipStatus::Good), MembershipWords::standingTone(MembershipStatus::Good)]);
        $this->assertSame(['Payment late (grace period)', Tone::Warning], [MembershipWords::standing(MembershipStatus::Grace), MembershipWords::standingTone(MembershipStatus::Grace)]);
        $this->assertSame(['Not started', Tone::Warning], [MembershipWords::standing(MembershipStatus::Pending), MembershipWords::standingTone(MembershipStatus::Pending)]);
        $this->assertSame(['Lapsed', Tone::Danger], [MembershipWords::standing(MembershipStatus::Lapsed), MembershipWords::standingTone(MembershipStatus::Lapsed)]);
        $this->assertSame(['Ended', Tone::Neutral], [MembershipWords::standing(MembershipStatus::Ended), MembershipWords::standingTone(MembershipStatus::Ended)]);
        $this->assertSame(['On hold', Tone::Neutral], [MembershipWords::standing('onHold'), MembershipWords::standingTone('onHold')]);
    }

    public function test_a_first_term_that_waits_for_a_program_is_said_where_a_plan_is_chosen_on_billing_and_in_an_admins_cells(): void
    {
        $program = new Reference(ContractAnswers::id('program'), '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'Sample orientation');
        $latest = (new \DateTimeImmutable('today'))->modify('+50 days');
        $waiting = self::membership($program, $latest->format('Y-m-d'));
        $noLimit = self::membership($program, null);
        $started = self::membership(null, null, $latest->format('Y-m-d'));

        $this->assertSame('Your membership starts when you complete Sample orientation, or on '.$latest->format('j M Y').' at the latest.', MembershipWords::firstTermStarts($waiting));
        $this->assertSame('Your membership starts when you complete Sample orientation.', MembershipWords::firstTermStarts($noLimit));
        $this->assertSame('', MembershipWords::firstTermStarts($started));
        $this->assertSame('Pending until Sample orientation', MembershipWords::paidThrough($waiting));
        $this->assertSame('Pending until Sample orientation', MembershipWords::paidThrough($noLimit));
        $this->assertSame('Starts on '.$latest->format('j M Y').' at the latest', MembershipWords::firstTermLatest($waiting));
        $this->assertNull(MembershipWords::firstTermLatest($noLimit));
        $this->assertSame($latest->format('j M Y'), MembershipWords::paidThrough($started));
        $this->assertNull(MembershipWords::firstTermLatest($started));
    }

    /**
     * A membership, its first term waiting for a program or paid through a day.
     *
     * @param  ?Reference  $program  The program its first term waits for; null for none.
     * @param  ?string  $startsBy  The day its first term starts at the latest; null for one that does not wait.
     * @param  ?string  $paidThrough  The day it is paid through.
     */
    private static function membership(?Reference $program, ?string $startsBy, ?string $paidThrough = null): Membership
    {
        $moment = new \DateTimeImmutable('now');

        return new Membership(ContractAnswers::id('membership'), '"r6f96ca44544be5941c670d54a1eaaf04"', new PersonReference(ContractAnswers::id('person'), '"r83d65b779d0aaf8d69b301dc102bcbd6"', 'Sample Member', null), new Reference(ContractAnswers::id('plan'), '"r2b481bba2b6995cd7f8edb4ec6e6ae19"', 'Sample plan'), null, null, $paidThrough, $program, $startsBy, null, null, MembershipStatus::Good, false, null, null, null, false, null, null, null, 0, null, null, $moment, $moment, null, null, null, null, null);
    }
}
