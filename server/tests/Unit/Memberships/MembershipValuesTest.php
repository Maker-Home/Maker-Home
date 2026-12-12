<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\Standing;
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
     * @return array<string, array{0: Standing, 1: Standing, 2: ?HookName}>
     */
    public static function transitions(): array
    {
        return [
            'started' => [Standing::Pending, Standing::Good, HookName::MembershipStarted],
            'started inside grace' => [Standing::Pending, Standing::Grace, HookName::MembershipStarted],
            'entered grace' => [Standing::Good, Standing::Grace, HookName::MembershipGraceStarted],
            'lapsed from grace' => [Standing::Grace, Standing::Lapsed, HookName::MembershipLapsed],
            'lapsed with no grace' => [Standing::Good, Standing::Lapsed, HookName::MembershipLapsed],
            'unchanged' => [Standing::Good, Standing::Good, null],
            'paid again' => [Standing::Lapsed, Standing::Good, null],
            'ended' => [Standing::Good, Standing::Ended, HookName::MembershipEnded],
            'ended from grace' => [Standing::Grace, Standing::Ended, HookName::MembershipEnded],
            'ended while lapsed' => [Standing::Lapsed, Standing::Ended, HookName::MembershipEnded],
            'ended before it began' => [Standing::Pending, Standing::Ended, null],
        ];
    }

    #[DataProvider('transitions')]
    public function test_each_change_announces_its_hook_and_no_other(Standing $before, Standing $after, ?HookName $hook): void
    {
        $this->assertSame($hook, MembershipAnnouncements::transition($before, $after));
    }

    public function test_good_ranks_above_every_other_standing_and_only_good_and_grace_are_members(): void
    {
        $ranked = Standing::cases();
        usort($ranked, static fn (Standing $one, Standing $other): int => $other->rank() <=> $one->rank());

        $this->assertSame([Standing::Good, Standing::Grace, Standing::Pending, Standing::Lapsed, Standing::Ended, Standing::Suspended], $ranked);
        $this->assertSame([Standing::Good, Standing::Grace], array_values(array_filter(Standing::cases(), static fn (Standing $standing): bool => $standing->isMember())));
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
