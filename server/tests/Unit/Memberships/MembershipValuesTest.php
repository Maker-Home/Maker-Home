<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Services\Memberships\MembershipAnnouncements;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The memberships part's small values: which change of standing announces which hook, how standings
 * rank, what each writer records, and the days a span covers.
 */
final class MembershipValuesTest extends TestCase
{
    /**
     * Each change of standing from one day to the next, and the hook it announces.
     *
     * @return array<string, array{0: MembershipStatus, 1: MembershipStatus, 2: ?HookName}>
     */
    public static function transitions(): array
    {
        return [
            'started' => [MembershipStatus::Pending, MembershipStatus::Good, HookName::MembershipStarted],
            'started inside grace' => [MembershipStatus::Pending, MembershipStatus::Grace, HookName::MembershipStarted],
            'entered grace' => [MembershipStatus::Good, MembershipStatus::Grace, HookName::MembershipGraceStarted],
            'lapsed from grace' => [MembershipStatus::Grace, MembershipStatus::Lapsed, HookName::MembershipLapsed],
            'lapsed with no grace' => [MembershipStatus::Good, MembershipStatus::Lapsed, HookName::MembershipLapsed],
            'unchanged' => [MembershipStatus::Good, MembershipStatus::Good, null],
            'paid again' => [MembershipStatus::Lapsed, MembershipStatus::Good, null],
            'ended' => [MembershipStatus::Good, MembershipStatus::Ended, HookName::MembershipEnded],
            'ended from grace' => [MembershipStatus::Grace, MembershipStatus::Ended, HookName::MembershipEnded],
            'ended while lapsed' => [MembershipStatus::Lapsed, MembershipStatus::Ended, HookName::MembershipEnded],
            'ended before it began' => [MembershipStatus::Pending, MembershipStatus::Ended, null],
        ];
    }

    #[DataProvider('transitions')]
    public function test_each_change_announces_its_hook_and_no_other(MembershipStatus $before, MembershipStatus $after, ?HookName $hook): void
    {
        $this->assertSame($hook, MembershipAnnouncements::transition($before, $after));
    }

    public function test_good_ranks_above_every_other_standing_and_only_good_and_grace_are_members(): void
    {
        $ranked = MembershipStatus::cases();
        usort($ranked, static fn (MembershipStatus $one, MembershipStatus $other): int => $other->rank() <=> $one->rank());

        $this->assertSame([MembershipStatus::Good, MembershipStatus::Grace, MembershipStatus::Pending, MembershipStatus::Lapsed, MembershipStatus::Ended, MembershipStatus::Suspended], $ranked);
        $this->assertSame([MembershipStatus::Good, MembershipStatus::Grace], array_values(array_filter(MembershipStatus::cases(), static fn (MembershipStatus $standing): bool => $standing->isMember())));
    }

    public function test_each_writer_of_a_span_records_its_own_source(): void
    {
        $this->assertSame(PeriodSource::Import, MembershipWriter::Import->periodSource());
        $this->assertSame(PeriodSource::Import, MembershipWriter::Settlement->periodSource());
        $this->assertSame(PeriodSource::Assignment, MembershipWriter::Assignment->periodSource());
        $this->assertSame(PeriodSource::Payment, MembershipWriter::Payment->periodSource());
    }

    public function test_a_span_covers_its_first_and_last_day_and_no_other(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $day = static fn (int $offset): string => MembershipDetails::addDays($today, $offset);
        $span = new PaidSpan($day(0), $day(30));

        $this->assertTrue($span->covers($day(0)));
        $this->assertTrue($span->covers($day(30)));
        $this->assertFalse($span->covers($day(31)));
        $this->assertFalse($span->covers($day(-1)));
    }
}
