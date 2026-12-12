<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Memberships\MembershipStatus;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use PHPUnit\Framework\TestCase;

/**
 * An admin's extension of a membership's grace, as the one function that derives standing reads it
 * (docs/design.md PAY-26, MEM-6): grace runs to the later of the plan's last day of grace and the day of
 * the extension in force, the newest made by the day asked about, while the term unpaid when it was made
 * is still unpaid; a clearing puts the plan's grace back; a day or a moment before an extension was made
 * reads as it did; and every change falls on a boundary day.
 */
final class MembershipDetailsGraceExtensionTest extends TestCase
{
    /** The last paid day of the sample span, in days after its first. */
    private const int LAST = 30;

    /** The plan's grace, in days. */
    private const int GRACE = 14;

    public function test_an_extension_holds_grace_to_its_day_and_the_membership_lapses_the_day_after(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 30]]);

        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + self::GRACE + 1));
        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 30));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 31));
        $this->assertSame(MembershipStatus::Good, $this->on($details, self::LAST), 'A paid day stays good.');
    }

    public function test_an_extension_made_while_lapsed_brings_it_back_into_grace_and_the_days_before_it_was_made_stay_lapsed(): void
    {
        $details = $this->getDetails([[self::LAST + 20, self::LAST + 25]]);

        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 19), 'A day before it was made reads as it did.');
        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 20));
        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 25));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 26));
    }

    public function test_an_extension_earlier_than_the_plans_grace_changes_nothing(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 5]]);
        $without = $this->getDetails([]);

        foreach (range(self::LAST - 1, self::LAST + self::GRACE + 2) as $offset) {
            $this->assertSame($this->on($without, $offset), $this->on($details, $offset), "Day {$offset}.");
        }
        $this->assertSame($this->day(self::LAST + self::GRACE), $details->graceEndsOn($this->day(self::LAST + 3)));
    }

    public function test_a_later_extension_replaces_an_earlier_from_the_day_it_was_made(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 40], [self::LAST + 10, self::LAST + 20]]);

        $this->assertSame($this->day(self::LAST + 40), $details->graceEndsOn($this->day(self::LAST + 9)));
        $this->assertSame($this->day(self::LAST + 20), $details->graceEndsOn($this->day(self::LAST + 10)));
        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 20));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 21));
    }

    public function test_a_clearing_puts_the_plans_grace_back_from_its_day(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 40], [self::LAST + 20, null]]);

        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 19));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 20), 'Past the plan\'s grace, a clearing lapses it on its day.');
        $this->assertSame($this->day(self::LAST + self::GRACE), $details->graceEndsOn($this->day(self::LAST + 20)));
    }

    public function test_two_rows_made_the_same_day_are_read_in_the_order_given(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 40], [self::LAST + 1, null]]);

        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + self::GRACE + 1));
    }

    public function test_the_last_day_of_grace_is_none_while_paid_or_before_any_span_and_counts_the_extension_after(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 30]]);

        $this->assertNull($details->graceEndsOn($this->day(self::LAST)));
        $this->assertNull($details->graceEndsOn($this->day(-1)));
        $this->assertSame($this->day(self::LAST + 30), $details->graceEndsOn($this->day(self::LAST + 2)));
        $this->assertSame($this->day(self::LAST + self::GRACE), $this->getDetails([])->graceEndsOn($this->day(self::LAST + 2)));
        $this->assertSame($this->day(self::LAST + 30), $details->graceLastDay($this->day(self::LAST), $this->day(self::LAST + 1)));
        $this->assertSame($this->day(self::LAST + self::GRACE), $details->graceLastDay($this->day(self::LAST), $this->day(self::LAST)), 'A day before it was made counts the plan\'s grace alone.');
    }

    public function test_an_extension_neither_starts_a_membership_nor_brings_back_one_that_ended(): void
    {
        $pending = new MembershipDetails([], GracePeriods::always(self::GRACE), extensions: $this->rows([[0, 40]]));
        $ended = new MembershipDetails([new PaidSpan($this->day(0), $this->day(self::LAST))], GracePeriods::always(self::GRACE), $this->day(self::LAST), null, $this->rows([[self::LAST + 1, self::LAST + 40]]));

        $this->assertSame(MembershipStatus::Pending, $pending->getStatusOn($this->day(5), false));
        $this->assertNull($pending->extensionInForceOn($this->day(5)), 'A membership with no paid day has no grace to extend.');
        $this->assertNull($pending->graceEndsOn($this->day(5)));
        $this->assertSame(MembershipStatus::Ended, $ended->getStatusOn($this->day(self::LAST + 5), false));
        $this->assertSame(MembershipStatus::Suspended, $this->getDetails([[self::LAST + 1, self::LAST + 30]])->getStatusOn($this->day(self::LAST + 20), true));
    }

    public function test_every_change_of_standing_with_extensions_falls_on_a_boundary_day(): void
    {
        $details = $this->getDetails([[self::LAST + 5, self::LAST + 25], [self::LAST + 30, self::LAST + 50], [self::LAST + 45, null], [self::LAST + 60, self::LAST + 62]]);
        $boundaries = $details->boundaryDays();

        foreach ([self::LAST + 5, self::LAST + 26, self::LAST + 30, self::LAST + 51, self::LAST + 45, self::LAST + 60, self::LAST + 63] as $offset) {
            $this->assertContains($this->day($offset), $boundaries, "Day {$offset} is a boundary.");
        }
        for ($offset = -5; $offset <= 130; $offset++) {
            if ($this->on($details, $offset - 1) !== $this->on($details, $offset)) {
                $this->assertContains($this->day($offset), $boundaries, "The change on day {$offset} is on a boundary.");
            }
        }
    }

    public function test_an_extension_gives_nothing_once_the_term_unpaid_when_it_was_made_is_paid(): void
    {
        $details = new MembershipDetails(
            [new PaidSpan($this->day(0), $this->day(self::LAST)), new PaidSpan($this->day(self::LAST + 1), $this->day(self::LAST + 30))],
            GracePeriods::always(self::GRACE),
            extensions: $this->rows([[self::LAST + 5, self::LAST + 80]]),
        );
        $partly = new MembershipDetails(
            [new PaidSpan($this->day(0), $this->day(self::LAST)), new PaidSpan($this->day(self::LAST + 1), $this->day(self::LAST + 3))],
            GracePeriods::always(self::GRACE),
            extensions: $this->rows([[self::LAST + 5, self::LAST + 80]]),
        );

        $this->assertSame(MembershipStatus::Grace, $this->on($details, self::LAST + 30 + self::GRACE));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details, self::LAST + 30 + self::GRACE + 1), 'The later term\'s grace is the plan\'s own.');
        $this->assertNull($details->extensionInForceOn($this->day(self::LAST + 40)));
        $this->assertSame(MembershipStatus::Grace, $this->on($partly, self::LAST + 60), 'Paid short of the day it was made, its term is still unpaid.');
        $this->assertSame(1, $partly->extensionInForceOn($this->day(self::LAST + 60)));
    }

    public function test_the_facts_as_of_a_moment_leave_out_a_row_made_after_it(): void
    {
        $details = $this->getDetails([[self::LAST + 1, self::LAST + 30]]);
        $madeAt = $details->extensions[0]['madeAt'];

        $this->assertSame([], $details->asOf($madeAt->modify('-1 second'))->extensions);
        $this->assertSame($details, $details->asOf($madeAt));
        $this->assertSame(MembershipStatus::Lapsed, $this->on($details->asOf($madeAt->modify('-1 second')), self::LAST + 20));
    }

    /**
     * The facts of the sample span with the plan's grace and some extensions.
     *
     * @param  list<array{0: int, 1: ?int}>  $rows  Each row, the oldest first: the day it was made and its last day of grace, in days after the span's first; null for a clearing.
     */
    private function getDetails(array $rows): MembershipDetails
    {
        return new MembershipDetails(
            [new PaidSpan($this->day(0), $this->day(self::LAST))],
            GracePeriods::always(self::GRACE),
            extensions: $this->rows($rows),
        );
    }

    /**
     * Rows of extensions, each made at noon UTC of its day, keyed from one.
     *
     * @param  list<array{0: int, 1: ?int}>  $rows  Each row, the oldest first: the day it was made and its last day of grace, in days after the span's first; null for a clearing.
     * @return list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>
     */
    private function rows(array $rows): array
    {
        $made = [];
        foreach ($rows as $index => [$from, $until]) {
            $made[] = ['key' => $index + 1, 'madeAt' => new \DateTimeImmutable($this->day($from).' 12:00:00', new \DateTimeZone('UTC')), 'from' => $this->day($from), 'until' => $until === null ? null : $this->day($until)];
        }

        return $made;
    }

    /**
     * The standing on a day, nobody suspended.
     *
     * @param  MembershipDetails  $details  The facts.
     * @param  int  $offset  Days after the span's first.
     */
    private function on(MembershipDetails $details, int $offset): MembershipStatus
    {
        return $details->getStatusOn($this->day($offset), false);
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
