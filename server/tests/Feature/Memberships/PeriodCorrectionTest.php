<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipActivity;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipSort;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Memberships\MembershipService;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;
use App\Support\Api\PageRequest;
use App\Support\Memberships\MembershipFilter;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * A paid span that ends earlier than recorded is corrected by a record of its own, never changed, and standing reads it
 * by its latest correction; one corrected to the day before its first day is withdrawn (MEM-6, MIG-3, MIG-25).
 */
final class PeriodCorrectionTest extends MembershipsTestCase
{
    private MembershipRepository $memberships;

    private MembershipStatuses $statuses;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(MembershipRepository::class);
        $this->statuses = $this->app->make(MembershipStatuses::class);
    }

    public function test_standing_for_a_day_after_the_corrected_end_is_no_longer_good_and_the_span_is_kept(): void
    {
        [$membership, $period] = $this->billedElsewhere(-10, 30);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(20)));

        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(10), MembershipWriter::Import));

        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);
        $this->assertSame(PeriodSource::Import, $correction->recorded_by);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(10)), 'The corrected last day is still paid.');
        $this->assertNotSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(20)), 'A day after the corrected end is no longer good.');
        $this->assertSame($this->fixture->day(10), $this->memberships->getPaidThrough($period));
        $this->assertSame($this->fixture->day(30), $this->stored(MembershipPeriod::class)->whereKey($period->id)->sole()->paid_through, 'The span itself is never changed.');
    }

    public function test_only_the_import_names_what_it_worked_a_span_out_from_and_only_its_invoices_or_the_companys_record(): void
    {
        [$membership] = $this->billedElsewhere(-10, 30);

        $term = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(-40), $this->fixture->day(-11), MembershipWriter::Import, PeriodSource::Invoices));
        $this->assertInstanceOf(MembershipPeriod::class, $term);
        $this->assertSame(PeriodSource::Invoices, $term->recorded_by);

        $refused = 0;
        foreach ([[MembershipWriter::Assignment, PeriodSource::Invoices, false], [MembershipWriter::Import, PeriodSource::Payment, true]] as [$writer, $source, $asImport]) {
            $write = fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(-70), $this->fixture->day(-41), $writer, $source);
            try {
                $asImport ? $this->actors->actingAs(self::importActor(), $write) : $write();
            } catch (\LogicException) {
                $refused++;
            }
        }
        $this->assertSame(2, $refused, 'Another writer naming a source, and the import naming one it does not work out, are refused.');
        $this->assertSame(2, $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count(), 'Nothing more is written.');
    }

    public function test_a_span_is_read_by_its_latest_correction(): void
    {
        [$membership, $period] = $this->billedElsewhere(-10, 30);
        $this->actors->actingAs(self::importActor(), function () use ($period): void {
            $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->memberships->correctPeriod($period, $this->fixture->day(20), MembershipWriter::Import));
            $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->memberships->correctPeriod($period, $this->fixture->day(5), MembershipWriter::Import));
        });

        $this->assertSame($this->fixture->day(5), $this->memberships->getPaidThrough($period));
        $this->assertNotSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(15)));
        $this->assertSame(2, $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $period->id)->count(), 'Each correction is kept.');
    }

    public function test_a_list_ordered_by_the_last_paid_day_reads_the_corrected_day(): void
    {
        $plan = $this->fixture->plan();
        [$shortened, $period] = $this->billedElsewhere(-10, 400, $plan);
        [$longer] = $this->billedElsewhere(-10, 300, $plan);
        $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(200), MembershipWriter::Import));

        $page = $this->app->make(MembershipService::class)->page(new MembershipFilter(planId: $plan->public_id, sort: MembershipSort::PaidThroughDescending), new PageRequest(null, 10));

        $this->assertNotInstanceOf(Refusal::class, $page);
        $this->assertSame([$longer->id, $shortened->id], array_map(static fn (MembershipView $view): int => $view->membership->id, $page->items));
    }

    public function test_a_correction_is_refused_outside_the_span_and_by_a_writer_the_guard_refuses(): void
    {
        [, $period] = $this->billedElsewhere(-10, 30);
        $here = $this->fixture->inGoodStanding();
        $herePeriod = $this->stored(MembershipPeriod::class)->where('membership_id', $here->id)->firstOrFail();

        $this->assertRefused(RefusalCode::InvalidArgument, $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(-12), MembershipWriter::Import)));
        $this->assertRefused(RefusalCode::InvalidArgument, $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(30), MembershipWriter::Import)));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->correctPeriod($period, $this->fixture->day(5), MembershipWriter::Payment));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($herePeriod, $this->fixture->day(1), MembershipWriter::Import)));
        $this->assertSame(0, $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', [$period->id, $herePeriod->id])->count());
    }

    public function test_a_span_withdrawn_by_a_correction_to_the_day_before_its_first_day_is_read_as_if_it_were_not_recorded(): void
    {
        $plan = $this->fixture->plan();
        [$membership, $period] = $this->billedElsewhere(-10, 30, $plan);
        [$longer] = $this->billedElsewhere(-10, 400, $plan);
        [$shorter] = $this->billedElsewhere(-10, 300, $plan);
        $withdraw = fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(-11), MembershipWriter::Import);

        $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->actors->actingAs(self::importActor(), $withdraw));

        $this->assertSame(MembershipStatus::Pending, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(0)), 'With its only span withdrawn, the membership stands as one with none: pending, never grace or lapsed.');
        $this->assertSame($this->fixture->day(-11), $this->memberships->getPaidThrough($period));
        $this->assertSame($this->fixture->day(30), $this->stored(MembershipPeriod::class)->whereKey($period->id)->sole()->paid_through, 'The span itself is never changed.');
        $this->assertRefused(RefusalCode::InvalidArgument, $this->actors->actingAs(self::importActor(), $withdraw));
        $this->assertSame(1, $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $period->id)->count(), 'A second withdrawal is refused.');

        $page = $this->app->make(MembershipService::class)->page(new MembershipFilter(planId: $plan->public_id, sort: MembershipSort::PaidThroughDescending), new PageRequest(null, 10));
        $this->assertNotInstanceOf(Refusal::class, $page);
        $this->assertSame([$membership->id, $longer->id, $shorter->id], array_map(static fn (MembershipView $view): int => $view->membership->id, $page->items), 'Ordered by the last paid day, it is placed as having none.');

        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Membership)->listLines($holder, MergedBound::newest(), 50);
        $this->assertSame([], array_values(array_filter($lines, static fn (ActivityLine $line): bool => $line->what === MembershipActivity::Started)), 'The activity list gives it no started line.');
    }

    public function test_the_audit_trail_names_a_correction_by_its_periods_membership(): void
    {
        [$membership, $period] = $this->billedElsewhere(-10, 30);
        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(10), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);

        $names = $this->app->make(AuditRecordNames::class)->of(['membership' => [$membership->public_id], 'membershipPeriodCorrection' => [$correction->public_id]]);

        $this->assertNotNull($names->name('membership', $membership->public_id));
        $this->assertSame($names->name('membership', $membership->public_id), $names->name('membershipPeriodCorrection', $correction->public_id), 'Two steps away, by way of its period.');
    }

    /**
     * A membership the import source bills, with one paid span the import recorded.
     *
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     * @param  ?Plan  $plan  Its plan; a new one when null.
     * @return array{0: Membership, 1: MembershipPeriod}
     */
    private function billedElsewhere(int $from, int $through, ?Plan $plan = null): array
    {
        $holder = $this->people->person();
        $plan ??= $this->fixture->plan();

        return $this->actors->actingAs(self::importActor(), function () use ($holder, $plan, $from, $through): array {
            $membership = $this->memberships->create(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $period = $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Import);
            $this->assertInstanceOf(MembershipPeriod::class, $period);

            return [$membership, $period];
        });
    }

    /**
     * Noon in the organization's time zone on a day some days from today.
     *
     * @param  int  $offset  How many days on.
     */
    private function noonOn(int $offset): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->fixture->day($offset), new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        $this->assertInstanceOf(\DateTimeImmutable::class, $day);

        return $day->setTime(12, 0);
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  object  $result  The answer.
     */
    private function assertRefused(RefusalCode $code, object $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
