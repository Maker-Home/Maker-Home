<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Memberships\Standing;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\PaidSpan;
use App\Support\Memberships\PauseSpan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one function that derives standing (docs/design.md MEM-6, MEM-8, MEM-10): each standing, and each
 * day on either side of every boundary, from the facts alone.
 */
final class MembershipFactsTest extends TestCase
{
    /** The last paid day of the sample span, in days after its first. */
    private const int LAST = 30;

    /**
     * The days around one span with a grace period of 14 days, in days after its first, and the
     * standing on each.
     *
     * @return array<string, array{0: int, 1: Standing}>
     */
    public static function boundaries(): array
    {
        return [
            'the day before the first' => [-1, Standing::Pending],
            'the first day' => [0, Standing::Good],
            'the last paid day' => [self::LAST, Standing::Good],
            'the first grace day' => [self::LAST + 1, Standing::Grace],
            'the last grace day' => [self::LAST + 14, Standing::Grace],
            'the first lapsed day' => [self::LAST + 15, Standing::Lapsed],
            'long after' => [self::LAST + 700, Standing::Lapsed],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_standing_on_each_side_of_every_boundary(int $day, Standing $expected): void
    {
        $facts = new MembershipFacts([$this->span()], [], GracePeriods::always(14));

        $this->assertSame($expected, $facts->standingOn($this->day($day), false));
    }

    public function test_with_no_grace_period_the_day_after_the_last_paid_day_is_lapsed(): void
    {
        $facts = new MembershipFacts([$this->span()], [], GracePeriods::always(0));

        $this->assertSame(Standing::Good, $facts->standingOn($this->day(self::LAST), false));
        $this->assertSame(Standing::Lapsed, $facts->standingOn($this->day(self::LAST + 1), false));
    }

    public function test_a_membership_with_no_span_is_pending_and_has_no_dates(): void
    {
        $facts = new MembershipFacts([], [], GracePeriods::always(14));

        $this->assertSame(Standing::Pending, $facts->standingOn($this->day(0), false));
        $this->assertNull($facts->startedOn());
        $this->assertNull($facts->paidThrough());
    }

    public function test_a_pause_inside_a_span_pauses_only_its_own_days(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(9), $this->day(19))], GracePeriods::always(14));

        $this->assertSame(Standing::Good, $facts->standingOn($this->day(8), false));
        $this->assertSame(Standing::Paused, $facts->standingOn($this->day(9), false));
        $this->assertSame(Standing::Paused, $facts->standingOn($this->day(18), false));
        $this->assertSame(Standing::Good, $facts->standingOn($this->day(19), false));
        $this->assertSame($this->day(self::LAST), $facts->paidThrough(), 'A pause moves no paid day.');
    }

    public function test_a_pause_with_no_day_to_resume_holds_until_it_is_given_one(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(9), null)], GracePeriods::always(14));

        $this->assertSame(Standing::Paused, $facts->standingOn($this->day(1500), false));
    }

    public function test_a_suspended_holder_is_suspended_whatever_the_span_says(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(9), null)], GracePeriods::always(14));

        $this->assertSame(Standing::Suspended, $facts->standingOn($this->day(4), true));
        $this->assertSame(Standing::Suspended, $facts->standingOn($this->day(14), true));
        $this->assertSame(Standing::Good, $facts->standingOn($this->day(4), false));
    }

    public function test_past_its_end_it_is_ended_and_not_in_grace(): void
    {
        $facts = new MembershipFacts([$this->span()], [], GracePeriods::always(14), $this->day(self::LAST));

        $this->assertSame(Standing::Good, $facts->standingOn($this->day(self::LAST), false));
        $this->assertSame(Standing::Ended, $facts->standingOn($this->day(self::LAST + 1), false));
    }

    public function test_canceled_it_runs_to_its_last_paid_day_and_then_ends(): void
    {
        $facts = new MembershipFacts([$this->span()], [], GracePeriods::always(14), null, $this->day(4));

        $this->assertSame(Standing::Good, $facts->standingOn($this->day(self::LAST), false));
        $this->assertSame(Standing::Ended, $facts->standingOn($this->day(self::LAST + 1), false));
    }

    public function test_a_span_with_no_end_covers_every_day_from_its_first(): void
    {
        $facts = new MembershipFacts([new PaidSpan($this->day(0), null)], [], GracePeriods::always(14));

        $this->assertSame(Standing::Pending, $facts->standingOn($this->day(-1), false));
        $this->assertSame(Standing::Good, $facts->standingOn($this->day(10000), false));
        $this->assertSame($this->day(0), $facts->startedOn());
        $this->assertNull($facts->paidThrough());
    }

    public function test_a_later_span_after_a_gap_is_good_again_and_the_gap_follows_the_earlier_span(): void
    {
        $facts = new MembershipFacts([new PaidSpan($this->day(61), $this->day(91)), $this->span()], [], GracePeriods::always(14));

        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 14), false));
        $this->assertSame(Standing::Lapsed, $facts->standingOn($this->day(60), false));
        $this->assertSame(Standing::Good, $facts->standingOn($this->day(61), false));
        $this->assertSame($this->day(0), $facts->startedOn());
        $this->assertSame($this->day(91), $facts->paidThrough());
    }

    public function test_a_pause_past_the_paid_through_day_leaves_the_whole_grace_for_after_it_resumes(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(self::LAST - 5), $this->day(self::LAST + 90))], GracePeriods::always(14));

        $this->assertSame(Standing::Paused, $facts->standingOn($this->day(self::LAST + 89), false));
        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 90), false), 'The day it resumes is the first grace day.');
        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 103), false), 'The fourteenth unpaused day after the paid-through day.');
        $this->assertSame(Standing::Lapsed, $facts->standingOn($this->day(self::LAST + 104), false));
    }

    public function test_a_pause_inside_the_grace_moves_its_end_by_the_days_paused(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(self::LAST + 3), $this->day(self::LAST + 13))], GracePeriods::always(14));

        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 2), false));
        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 24), false));
        $this->assertSame(Standing::Lapsed, $facts->standingOn($this->day(self::LAST + 25), false));
    }

    public function test_a_pause_with_no_day_to_resume_begun_in_the_grace_leaves_it_in_grace_before_it(): void
    {
        $facts = new MembershipFacts([$this->span()], [new PauseSpan($this->day(self::LAST + 3), null)], GracePeriods::always(14));

        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 2), false));
        $this->assertSame(Standing::Paused, $facts->standingOn($this->day(self::LAST + 3), false));
    }

    public function test_the_grace_that_held_on_a_day_is_the_one_read_for_that_day(): void
    {
        $grace = new GracePeriods([['from' => $this->day(-100), 'days' => 14], ['from' => $this->day(self::LAST + 10), 'days' => 3]]);
        $facts = new MembershipFacts([$this->span()], [], $grace);

        $this->assertSame(Standing::Grace, $facts->standingOn($this->day(self::LAST + 9), false), 'Fourteen days held on the ninth day after.');
        $this->assertSame(Standing::Lapsed, $facts->standingOn($this->day(self::LAST + 10), false), 'Three days held from the tenth.');
        $this->assertSame(14, $grace->on($this->day(-200)), 'A day before every grace on file reads the first.');
        $this->assertContains($this->day(self::LAST + 10), $facts->boundaryDays());
    }

    public function test_every_change_of_standing_falls_on_a_boundary_day(): void
    {
        $facts = new MembershipFacts(
            [$this->span(), new PaidSpan($this->day(70), $this->day(90))],
            [new PauseSpan($this->day(self::LAST - 2), $this->day(self::LAST + 4)), new PauseSpan($this->day(80), null)],
            new GracePeriods([['from' => $this->day(-10), 'days' => 14], ['from' => $this->day(50), 'days' => 2]]),
            $this->day(120),
        );
        $boundaries = $facts->boundaryDays();

        for ($offset = -5; $offset <= 130; $offset++) {
            if ($facts->standingOn($this->day($offset - 1), false) !== $facts->standingOn($this->day($offset), false)) {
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

        $this->assertSame(sprintf('%04d-03-01', $year), MembershipFacts::addDays(sprintf('%04d-02-28', $year), 2));
        $this->assertSame(sprintf('%04d-01-01', $year + 1), MembershipFacts::addDays(sprintf('%04d-12-31', $year), 1));
        $this->assertSame(sprintf('%04d-02-29', $year), MembershipFacts::addDays(sprintf('%04d-03-01', $year), -1));
    }

    public function test_a_day_not_written_as_a_day_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        MembershipFacts::addDays('the first of March', 1);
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
        return MembershipFacts::addDays((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'), $offset);
    }
}
