<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Memberships\MembershipStatus;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one function that derives standing (docs/design.md MEM-6, MEM-10, MEM-24): each standing, and each
 * day on either side of every boundary, from the facts alone.
 */
final class MembershipDetailsTest extends TestCase
{
    /** The last paid day of the sample span, in days after its first. */
    private const int LAST = 30;

    /**
     * The days around one span with a grace period of 14 days, in days after its first, and the
     * standing on each.
     *
     * @return array<string, array{0: int, 1: MembershipStatus}>
     */
    public static function boundaries(): array
    {
        return [
            'the day before the first' => [-1, MembershipStatus::Pending],
            'the first day' => [0, MembershipStatus::Good],
            'the last paid day' => [self::LAST, MembershipStatus::Good],
            'the first grace day' => [self::LAST + 1, MembershipStatus::Grace],
            'the last grace day' => [self::LAST + 14, MembershipStatus::Grace],
            'the first lapsed day' => [self::LAST + 15, MembershipStatus::Lapsed],
            'long after' => [self::LAST + 700, MembershipStatus::Lapsed],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_standing_on_each_side_of_every_boundary(int $day, MembershipStatus $expected): void
    {
        $details = new MembershipDetails([$this->span()], GracePeriods::always(14));

        $this->assertSame($expected, $details->getStatusOn($this->day($day), false));
    }

    public function test_with_no_grace_period_the_day_after_the_last_paid_day_is_lapsed(): void
    {
        $details = new MembershipDetails([$this->span()], GracePeriods::always(0));

        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(self::LAST), false));
        $this->assertSame(MembershipStatus::Lapsed, $details->getStatusOn($this->day(self::LAST + 1), false));
    }

    public function test_the_last_day_is_the_end_set_or_for_one_canceled_the_later_of_its_last_paid_day_and_the_day_canceled(): void
    {
        $grace = GracePeriods::always(14);

        $this->assertNull((new MembershipDetails([$this->span()], $grace))->lastDay());
        $this->assertSame($this->day(self::LAST), (new MembershipDetails([$this->span()], $grace, canceledOn: $this->day(5)))->lastDay(), 'Canceled while paid, it runs to its last paid day.');
        $this->assertSame($this->day(self::LAST + 3), (new MembershipDetails([$this->span()], $grace, canceledOn: $this->day(self::LAST + 3)))->lastDay(), 'Canceled in grace, it runs to the day it was canceled.');
        $this->assertSame($this->day(10), (new MembershipDetails([$this->span()], $grace, $this->day(10), $this->day(5)))->lastDay(), 'An end set earlier stands.');
        $this->assertSame($this->day(12), (new MembershipDetails([], $grace, $this->day(12)))->lastDay());
        $this->assertSame(MembershipStatus::Ended, (new MembershipDetails([$this->span()], $grace, canceledOn: $this->day(self::LAST + 3)))->getStatusOn($this->day(self::LAST + 4), false));
    }

    public function test_a_membership_with_no_span_is_pending_and_has_no_dates(): void
    {
        $details = new MembershipDetails([], GracePeriods::always(14));

        $this->assertSame(MembershipStatus::Pending, $details->getStatusOn($this->day(0), false));
        $this->assertNull($details->startedOn());
        $this->assertNull($details->paidThrough());
    }

    public function test_a_suspended_holder_is_suspended_whatever_the_span_says(): void
    {
        $details = new MembershipDetails([$this->span()], GracePeriods::always(14));

        $this->assertSame(MembershipStatus::Suspended, $details->getStatusOn($this->day(4), true));
        $this->assertSame(MembershipStatus::Suspended, $details->getStatusOn($this->day(14), true));
        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(4), false));
    }

    public function test_past_its_end_it_is_ended_and_not_in_grace(): void
    {
        $details = new MembershipDetails([$this->span()], GracePeriods::always(14), $this->day(self::LAST));

        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(self::LAST), false));
        $this->assertSame(MembershipStatus::Ended, $details->getStatusOn($this->day(self::LAST + 1), false));
    }

    public function test_canceled_it_runs_to_its_last_paid_day_and_then_ends(): void
    {
        $details = new MembershipDetails([$this->span()], GracePeriods::always(14), null, $this->day(4));

        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(self::LAST), false));
        $this->assertSame(MembershipStatus::Ended, $details->getStatusOn($this->day(self::LAST + 1), false));
    }

    public function test_a_span_with_no_end_covers_every_day_from_its_first(): void
    {
        $details = new MembershipDetails([new PaidSpan($this->day(0), null)], GracePeriods::always(14));

        $this->assertSame(MembershipStatus::Pending, $details->getStatusOn($this->day(-1), false));
        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(10000), false));
        $this->assertSame($this->day(0), $details->startedOn());
        $this->assertNull($details->paidThrough());
    }

    public function test_a_first_term_that_waits_is_good_every_day_paid_through_none_and_then_reads_as_its_correction_gives_it(): void
    {
        $waiting = new MembershipDetails([new PaidSpan($this->day(0), null)], GracePeriods::always(14));
        foreach ([0, 59, 60, 400] as $day) {
            $this->assertSame(MembershipStatus::Good, $waiting->getStatusOn($this->day($day), false));
        }
        $this->assertNull($waiting->paidThrough());
        $this->assertNull($waiting->lastDay(), 'It ends on no day.');

        // Started on day 60, the correction ends the span a month on.
        $started = new MembershipDetails([new PaidSpan($this->day(0), $this->day(90))], GracePeriods::always(14));
        $this->assertSame(MembershipStatus::Good, $started->getStatusOn($this->day(90), false));
        $this->assertSame(MembershipStatus::Grace, $started->getStatusOn($this->day(91), false));
        $this->assertSame([$this->day(0), $this->day(90)], [$started->startedOn(), $started->paidThrough()]);
    }

    public function test_a_later_span_after_a_gap_is_good_again_and_the_gap_follows_the_earlier_span(): void
    {
        $details = new MembershipDetails([new PaidSpan($this->day(61), $this->day(91)), $this->span()], GracePeriods::always(14));

        $this->assertSame(MembershipStatus::Grace, $details->getStatusOn($this->day(self::LAST + 14), false));
        $this->assertSame(MembershipStatus::Lapsed, $details->getStatusOn($this->day(60), false));
        $this->assertSame(MembershipStatus::Good, $details->getStatusOn($this->day(61), false));
        $this->assertSame($this->day(0), $details->startedOn());
        $this->assertSame($this->day(91), $details->paidThrough());
    }

    public function test_the_grace_that_held_on_a_day_is_the_one_read_for_that_day(): void
    {
        $grace = new GracePeriods([['from' => $this->day(-100), 'days' => 14], ['from' => $this->day(self::LAST + 10), 'days' => 3]]);
        $details = new MembershipDetails([$this->span()], $grace);

        $this->assertSame(MembershipStatus::Grace, $details->getStatusOn($this->day(self::LAST + 9), false), 'Fourteen days held on the ninth day after.');
        $this->assertSame(MembershipStatus::Lapsed, $details->getStatusOn($this->day(self::LAST + 10), false), 'Three days held from the tenth.');
        $this->assertSame(14, $grace->on($this->day(-200)), 'A day before every grace on file reads the first.');
        $this->assertContains($this->day(self::LAST + 10), $details->boundaryDays());
    }

    public function test_every_change_of_standing_falls_on_a_boundary_day(): void
    {
        $details = new MembershipDetails(
            [$this->span(), new PaidSpan($this->day(70), $this->day(90))],
            new GracePeriods([['from' => $this->day(-10), 'days' => 14], ['from' => $this->day(50), 'days' => 2]]),
            $this->day(120),
        );
        $boundaries = $details->boundaryDays();

        for ($offset = -5; $offset <= 130; $offset++) {
            if ($details->getStatusOn($this->day($offset - 1), false) !== $details->getStatusOn($this->day($offset), false)) {
                $this->assertContains($this->day($offset), $boundaries, "The change on day {$offset} is on a boundary.");
            }
        }
    }

    public function test_days_are_counted_across_months_years_and_leap_days(): void
    {
        $year = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y');
        while (! checkdate(2, 29, $year)) {
            $year++;
        }

        $this->assertSame(sprintf('%04d-03-01', $year), MembershipDetails::addDays(sprintf('%04d-02-28', $year), 2));
        $this->assertSame(sprintf('%04d-01-01', $year + 1), MembershipDetails::addDays(sprintf('%04d-12-31', $year), 1));
        $this->assertSame(sprintf('%04d-02-29', $year), MembershipDetails::addDays(sprintf('%04d-03-01', $year), -1));
    }

    public function test_a_day_not_written_as_a_day_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        MembershipDetails::addDays('the first of March', 1);
    }

    /**
     * The sample span: from its first day through its last paid day.
     */
    private function span(): PaidSpan
    {
        return new PaidSpan($this->day(0), $this->day(self::LAST));
    }

    /**
     * A day counted from the first day of the sample span, which is today by the clock.
     *
     * @param  int  $offset  Days after the first.
     */
    private function day(int $offset): string
    {
        return MembershipDetails::addDays((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'), $offset);
    }
}
