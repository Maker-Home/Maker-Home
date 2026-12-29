<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Billing\BillingDays;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Billing\BillingAccount;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\NewMembership;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * Each account's billing day: begun once at the first paid term here, kept through a change of payer, carried with a
 * membership moved between accounts, read from the mirror for a source-billed account, and kept through a merge
 * (PAY-33, PAY-29, PAY-44).
 *
 * A rule that needs a short month or a 31st is in the years written below, since the days are otherwise counted from
 * today.
 */
final class BillingDaysTest extends MembershipsTestCase
{
    /** A leap year, for a rule that needs a February of 29 days. */
    private const int LEAP_YEAR = 2028;

    /** A common year, for a rule that needs a February of 28 days. */
    private const int COMMON_YEAR = 2029;

    private BillingDays $billingDays;

    private MembershipRepository $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->billingDays = $this->app->make(BillingDays::class);
        $this->memberships = $this->app->make(MembershipRepository::class);
    }

    public function test_a_day_begun_twice_for_one_account_is_one_row(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $first = $this->begin($membership, $this->fixture->day(-5));
        $second = $this->begin($membership, $this->fixture->day(0));

        $this->assertSame($this->fixture->day(-5), $first->countedFrom);
        $this->assertSame($this->fixture->day(-5), $second->countedFrom, 'An account that has a day keeps it.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
        $this->assertSame($membership->id, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->sole()->membership_id, 'The row names the membership it was begun for.');
        $this->assertSame($this->fixture->day(-5), $this->billingDays->forMembership($membership)?->countedFrom);
    }

    public function test_a_day_begun_with_none_given_is_today(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->assertSame($this->fixture->day(0), $this->begin($membership)->countedFrom);
    }

    public function test_a_day_begun_late_in_the_evening_behind_utc_is_the_organizations_day(): void
    {
        $day = self::COMMON_YEAR.'-01-31';
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/Los_Angeles');
        $evening = CarbonImmutable::createFromFormat('!Y-m-d H:i', "{$day} 21:30", 'America/Los_Angeles');
        $this->assertInstanceOf(CarbonImmutable::class, $evening);
        $this->travelTo($evening);
        $this->assertNotSame($day, $evening->utc()->format('Y-m-d'), 'In UTC it is the next day already.');
        $membership = $this->fixture->inGoodStanding();

        $begun = $this->begin($membership);

        $this->assertSame($day, $begun->countedFrom);
        $nextMonth = CarbonImmutable::parse($day, 'UTC')->addDay();
        $this->assertSame($nextMonth->endOfMonth()->format('Y-m-d'), $begun->monthsAfter($day, 1), 'The next month is short, so its billing day is its last.');
    }

    public function test_an_account_with_no_day_begun_answers_none_and_reading_writes_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        ['household' => $household] = $this->fixture->family();
        $entries = $this->auditEntries();

        $this->assertNull($this->billingDays->forMembership($membership));
        $this->assertNull($this->billingDays->forHousehold($household));
        $this->assertSame($entries, $this->auditEntries());
    }

    public function test_every_write_outside_a_transaction_is_refused_and_writes_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [$handedOver] = $this->billedElsewhere(-20, 30);
        $writes = [
            'begin' => fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $this->fixture->day(0)),
            'takeOver' => fn (): BillingDay|Refusal => $this->billingDays->takeOver($handedOver),
        ];

        foreach ($writes as $name => $write) {
            try {
                $write();
                $this->fail("{$name} wrote a billing day with no transaction open.");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('inside the transaction', $refused->getMessage(), $name);
            }
        }
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->whereIn('person_id', [$membership->payer_person_id, $handedOver->payer_person_id])->count());
    }

    public function test_an_individual_memberships_day_is_its_payers_and_not_its_holders(): void
    {
        $holder = $this->people->person();
        $payer = $this->people->person();
        $membership = $this->paid($holder, -10, 20, $payer);

        $this->assertSame($this->fixture->day(-10), $this->begin($membership, $this->fixture->day(-10))->countedFrom);

        $this->assertSame($this->fixture->day(-10), $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->sole()->counted_from);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $holder->id)->count(), 'No day is the holder\'s.');
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forMembership($this->reread($membership))?->countedFrom);
        $ownOfHolder = $this->paid($holder, -3, 27);
        $this->assertNull($this->billingDays->forMembership($ownOfHolder), 'The holder\'s own account has no day.');
    }

    public function test_a_households_day_stays_when_its_payer_changes(): void
    {
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        $this->begin($membership, $this->fixture->day(-10));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count());
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count(), 'A household\'s day is the household\'s, not its payer\'s.');

        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($household, $adult));

        $this->assertSame($this->fixture->day(-10), $this->billingDays->forHousehold($household)?->countedFrom);
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forMembership($this->reread($membership))?->countedFrom, 'The new payer is charged on the household\'s day.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count(), 'A change of payer moves no row.');
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->whereIn('person_id', [$payer->id, $adult->id])->count());
    }

    public function test_a_source_billed_accounts_day_is_the_day_after_the_mirrors_paid_through_day_and_follows_a_correction(): void
    {
        [$membership, $period] = $this->billedElsewhere(-20, 30);

        $this->assertSame($this->fixture->day(31), $this->billingDays->forMembership($membership)?->countedFrom);

        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(10), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);

        $this->assertTrue($this->billingDays->forMembership($membership)?->isOn($this->fixture->day(11)), 'The day after the corrected one, never the span\'s own column.');
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'No row is kept for what the source bills.');
    }

    public function test_a_source_billed_accounts_day_comes_from_the_span_that_stands_where_the_newest_is_withdrawn(): void
    {
        [$membership] = $this->billedElsewhere(-20, 30);
        $newest = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(40), $this->fixture->day(60), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriod::class, $newest);
        $this->assertSame($this->fixture->day(61), $this->billingDays->forMembership($membership)?->countedFrom);

        $withdrawal = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($newest, $this->fixture->day(39), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $withdrawal);

        $this->assertSame($this->fixture->day(31), $this->billingDays->forMembership($membership)?->countedFrom, 'The withdrawn span is passed by.');
        $this->assertSame([$this->fixture->day(31)], array_map(static fn (?BillingDay $day): ?string => $day?->countedFrom, array_values($this->billingDays->forMemberships([$membership]))));
    }

    public function test_a_source_billed_membership_with_no_paid_span_has_no_day(): void
    {
        $membership = $this->actors->actingAs(self::importActor(), fn (): Membership|Refusal => $this->memberships->create(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource)));
        $this->assertInstanceOf(Membership::class, $membership);

        $this->assertNull($this->billingDays->forMembership($membership));
        $this->assertRefusal(RefusalCode::InvalidArgument, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($membership)));
    }

    public function test_no_day_is_begun_here_for_a_membership_the_source_bills(): void
    {
        [$membership] = $this->billedElsewhere(-20, 30);

        $this->assertRefusal(RefusalCode::InChargeElsewhere, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $this->fixture->day(0))));
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_the_hand_over_writes_the_day_from_the_mirror_once_and_the_first_term_here_starts_the_day_after_the_paid_through_day(): void
    {
        [$membership, $period] = $this->billedElsewhere(-20, 30);
        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(12), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);

        $day = $this->handOver($membership);
        $again = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($this->reread($membership))));

        $firstTerm = new Term($day, PlanTerm::Monthly, Term::addDays($this->fixture->day(12), 1));
        $this->assertSame($this->fixture->day(13), $firstTerm->firstDay, 'The first term here starts the day after the corrected paid-through day.');
        $this->assertSame($day->countedFrom, $again->countedFrom);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'Handed over twice, one row.');
        $this->assertSame($day->countedFrom, $this->billingDays->forMembership($this->reread($membership))?->countedFrom, 'Billed here, the row is read.');
    }

    public function test_a_households_membership_handed_over_is_the_households_day(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->people->household();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($household, $payer): Membership {
            $membership = $this->memberships->create(new NewMembership($payer, $this->fixture->plan(4), household: $household, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(-20), $this->fixture->day(30), MembershipWriter::Import));

            return $membership;
        });
        $this->assertSame($this->fixture->day(31), $this->billingDays->forHousehold($household)?->countedFrom, 'While the source bills it, the household\'s day is the mirror\'s.');

        $day = $this->handOver($membership);

        $this->assertSame($day->countedFrom, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->sole()->counted_from);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
        $this->assertSame($day->countedFrom, $this->billingDays->forHousehold($household)?->countedFrom);
    }

    public function test_a_hand_over_onto_an_account_whose_day_stands_for_nothing_running_writes_the_mirrors_day(): void
    {
        $payer = $this->people->person();
        $ended = $this->paid($payer, -60, -30);
        $this->begin($ended, $this->fixture->day(-60));
        [$membership] = $this->billedElsewhere(-20, 30, $payer);

        $day = $this->handOver($membership);

        $this->assertSame($this->fixture->day(31), $day->countedFrom);
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
        $this->assertSame($day->countedFrom, $this->billingDays->forMembership($this->reread($ended))?->countedFrom, 'The account has one day, and it is the new one.');
    }

    public function test_a_hand_over_or_a_come_back_moves_no_day_of_another_membership_that_runs_on_the_account(): void
    {
        $payer = $this->people->person();
        $running = $this->paid($payer, -10, 20);
        $this->begin($running, $this->fixture->day(-10));
        [$handedOver] = $this->billedElsewhere(-20, 30, $payer);
        $lapsed = $this->paid($payer, -60, -30);

        $this->assertSame($this->fixture->day(-10), $this->handOver($handedOver)->countedFrom, 'The hand-over is answered the day the account has, to bill the part term into step.');
        $this->assertSame($this->fixture->day(-10), $this->begin($lapsed, $this->fixture->day(0))->countedFrom);

        $rows = $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->orderBy('id')->get();
        $this->assertSame([$this->fixture->day(-10)], array_values(array_unique($rows->pluck('counted_from')->all())), 'Every row restates the one day.');
        $this->assertSame([$running->id, $handedOver->id, $lapsed->id], $rows->pluck('membership_id')->all(), 'Each membership answered the day has a row naming it.');
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forMembership($this->reread($running))?->countedFrom);
    }

    public function test_a_hand_over_run_again_after_a_term_paid_here_keeps_a_day_counted_from_the_31st(): void
    {
        $year = self::COMMON_YEAR;
        $payer = $this->people->person();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($payer, $year): Membership {
            $membership = $this->memberships->create(new NewMembership($payer, $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, sprintf('%04d-12-31', $year - 1), "{$year}-01-30", MembershipWriter::Import));

            return $membership;
        });
        $this->assertSame(31, $this->handOver($membership)->dayOfMonth);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($this->reread($membership), "{$year}-01-31", "{$year}-02-27", MembershipWriter::Payment));

        $again = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($this->reread($membership))));

        $this->assertSame(31, $again->dayOfMonth, 'The term paid here is not the mirror, and the day stays the 31st.');
        $this->assertTrue($again->isOn("{$year}-02-28"));
        $this->assertSame("{$year}-03-31", $again->onOrAfter("{$year}-03-01"));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
    }

    /**
     * The days of the month the source bills on that a February does not have, in a leap year and a
     * common one.
     *
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function shortMonthDays(): array
    {
        return [
            'the 29th, common year' => [29, false],
            'the 30th, common year' => [30, false],
            'the 31st, common year' => [31, false],
            'the 29th, leap year' => [29, true],
            'the 30th, leap year' => [30, true],
            'the 31st, leap year' => [31, true],
        ];
    }

    #[DataProvider('shortMonthDays')]
    public function test_a_membership_handed_over_in_a_short_month_keeps_the_day_the_source_billed_on(int $dayOfMonth, bool $leap): void
    {
        $year = $leap ? self::LEAP_YEAR : self::COMMON_YEAR;
        $february = $leap ? 29 : 28;
        $chargedInFebruary = sprintf('%04d-02-%02d', $year, min($dayOfMonth, $february));
        $payer = $this->people->person();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($payer, $year, $dayOfMonth, $chargedInFebruary): Membership {
            $membership = $this->memberships->create(new NewMembership($payer, $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, sprintf('%04d-01-%02d', $year, $dayOfMonth), Term::addDays($chargedInFebruary, -1), MembershipWriter::Import));

            return $membership;
        });

        $day = $this->handOver($membership);

        $this->assertSame($dayOfMonth, $day->dayOfMonth);
        $this->assertTrue($day->isOn($chargedInFebruary), 'The first charge here falls where the source\'s would have.');
        $this->assertSame(sprintf('%04d-03-%02d', $year, $dayOfMonth), $day->monthsAfter($chargedInFebruary, 1), 'And March is back on the day the source billed on.');
        $this->assertSame($chargedInFebruary, (new Term($day, PlanTerm::Monthly, $chargedInFebruary))->firstDay);
    }

    public function test_a_member_who_comes_back_after_an_end_starts_a_new_billing_day_that_day(): void
    {
        $membership = $this->fixture->lapsed();
        $this->begin($membership, $this->fixture->day(-60));

        $back = $this->begin($membership, $this->fixture->day(0));
        $again = $this->begin($membership, $this->fixture->day(0));

        $this->assertSame($this->fixture->day(0), $back->countedFrom);
        $this->assertSame($this->fixture->day(0), $again->countedFrom);
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'The first day stays, and the same day asked twice is one row.');
        $this->assertSame($this->fixture->day(0), $this->billingDays->forMembership($membership)?->countedFrom);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(29), MembershipWriter::Payment));
        $this->assertSame($this->fixture->day(0), $this->begin($membership, $this->fixture->day(5))->countedFrom, 'Running again, it is answered the day the account has.');
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_a_come_back_on_a_day_before_a_term_already_recorded_is_refused(): void
    {
        $membership = $this->fixture->lapsed();
        $this->begin($membership, $this->fixture->day(-60));
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(3), $this->fixture->day(32), MembershipWriter::Payment));

        $refused = DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $this->fixture->day(0)));

        $this->assertRefusal(RefusalCode::InvalidArgument, $refused);
        $this->assertArrayHasKey('day', $refused instanceof Refusal ? $refused->fields : []);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_a_come_back_whose_term_is_recorded_first_is_begun_as_when_it_is_recorded_after(): void
    {
        $membership = $this->fixture->lapsed();
        $this->begin($membership, $this->fixture->day(-60));

        $back = DB::transaction(function () use ($membership): BillingDay|Refusal {
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(29), MembershipWriter::Payment));

            return $this->billingDays->begin($membership, $this->fixture->day(0));
        });

        $this->assertSame($this->fixture->day(0), $this->assertDay($back)->countedFrom, 'The term begun is not a day paid for before it.');
    }

    public function test_a_handed_over_membership_ended_early_keeps_its_day_through_its_grace_and_comes_back_on_a_new_day_after(): void
    {
        [$membership, $period] = $this->billedElsewhere(-100, 279);
        $handedOver = $this->handOver($membership);
        $this->assertSame($this->fixture->day(280), $handedOver->countedFrom, 'A yearly member handed over is next charged months ahead.');
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->memberships->correctPeriod($period, $this->fixture->day(-5), MembershipWriter::Payment), 'Ended early.');

        $inGrace = $this->begin($this->reread($membership), $this->fixture->day(0));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->memberships->correctPeriod($period, $this->fixture->day(-40), MembershipWriter::Payment));
        $back = $this->begin($this->reread($membership), $this->fixture->day(0));

        $this->assertSame($this->fixture->day(280), $inGrace->countedFrom, 'In grace the membership has not ended, and its day stands.');
        $this->assertSame($this->fixture->day(0), $back->countedFrom, 'Lapsed, it has, and the member comes back on a new day.');
        $this->assertSame($this->fixture->day(0), $this->billingDays->forMembership($this->reread($membership))?->countedFrom);
    }

    public function test_a_come_back_beside_an_assignment_ended_early_and_a_membership_the_source_bills_is_begun(): void
    {
        $payer = $this->people->person();
        $lapsed = $this->paid($payer, -60, -30);
        $this->begin($lapsed, $this->fixture->day(-60));
        $assigned = $this->memberships->assign($payer, $this->fixture->plan(), 'Gives time on the weekend.', null, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $assigned);
        $this->assertInstanceOf(Membership::class, $this->memberships->end($assigned, null, 'Stopped coming.', ActedBy::person($this->people->person())));
        $this->billedElsewhere(-20, 300, $payer);

        $back = $this->begin($lapsed, $this->fixture->day(0));

        $this->assertSame($this->fixture->day(0), $back->countedFrom, 'An assignment ended is paid for no longer, and what the source bills holds no day here.');
    }

    public function test_a_rejoin_on_a_new_membership_after_the_old_one_ended_starts_a_new_day(): void
    {
        $payer = $this->people->person();
        $old = $this->paid($payer, -90, -40);
        $this->begin($old, $this->fixture->day(-90));
        $new = $this->paid($payer, 0, 30);

        $this->assertSame($this->fixture->day(0), $this->begin($new, $this->fixture->day(0))->countedFrom);
        $this->assertSame($this->fixture->day(0), $this->begin($new, $this->fixture->day(3))->countedFrom, 'Begun twice, one day.');
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_membership_moved_to_a_households_account_and_back_carries_its_day(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->people->household();
        $membership = $this->paid($payer, -10, 20);
        $this->begin($membership, $this->fixture->day(-10));

        // The record is moved between accounts through its audit path, as the memberships part's own change writes
        // it.
        $this->moveTo($membership, $household);
        $onHousehold = $this->begin($this->reread($membership), $this->fixture->day(0));
        $this->moveTo($membership, null);
        $backHome = $this->begin($this->reread($membership), $this->fixture->day(5));

        $this->assertSame($this->fixture->day(-10), $onHousehold->countedFrom, 'Moved onto the household, it is billed on the day it had.');
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forHousehold($household)?->countedFrom);
        $this->assertSame($this->fixture->day(-10), $backHome->countedFrom);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_begin_made_with_a_membership_read_before_a_merge_lands_on_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $membership = $this->paid($merged, -10, 20);
        $readBefore = $this->reread($membership);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $begun = $this->begin($readBefore, $this->fixture->day(-10));

        $this->assertSame($this->fixture->day(-10), $begun->countedFrom);
        $this->assertSame(0, DB::table('billing_days')->where('person_id', $merged->id)->count(), 'Nothing lands on the person merged away.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->count());
    }

    public function test_a_write_waits_for_the_accounts_lock_and_answers_unavailable_past_the_wait(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $shortWait = $this->app->make(BillingDays::class, ['lockWaitSeconds' => 0.2]);
        $other = $this->otherConnection();
        $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([BillingDays::lockName(BillingAccount::of($membership))]);

        try {
            $result = DB::transaction(fn (): BillingDay|Refusal => $shortWait->begin($membership, $this->fixture->day(0)));
        } finally {
            $other->exec('SELECT pg_advisory_unlock_all()');
        }

        $this->assertRefusal(RefusalCode::Unavailable, $result);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
        $this->assertSame($this->fixture->day(0), $this->begin($membership, $this->fixture->day(0))->countedFrom, 'Once let go, it is taken.');
    }

    public function test_a_merge_of_two_people_whose_memberships_run_on_different_days_is_refused(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->begin($this->fixture->inGoodStanding(holder: $kept), $this->fixture->day(-20));
        $this->begin($this->fixture->inGoodStanding(holder: $merged), $this->fixture->day(-12));

        $refused = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::BillingDayConflict, $refused->code);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $merged->id)->count(), 'Nothing moved.');
        $this->assertNull($this->stored(Person::class)->whereKey($merged->id)->sole()->merged_into_person_id);
    }

    /**
     * Which of the two merged pays for the membership that runs, and whose row was written first.
     *
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function oneRunning(): array
    {
        return [
            'the kept one runs, its row written first' => [true, true],
            'the kept one runs, its row written last' => [true, false],
            'the merged one runs, its row written first' => [false, true],
            'the merged one runs, its row written last' => [false, false],
        ];
    }

    #[DataProvider('oneRunning')]
    public function test_after_a_merge_the_kept_account_has_the_day_of_the_membership_that_runs_whatever_the_order_of_the_rows(bool $keptRuns, bool $keptFirst): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptOwn = $keptRuns ? $this->paid($kept, -20, 10) : $this->paid($kept, -70, -40);
        $mergedOwn = $keptRuns ? $this->paid($merged, -70, -40) : $this->paid($merged, -20, 10);
        $runningDay = $this->fixture->day(-20);
        $endedDay = $this->fixture->day(-70);
        foreach ($keptFirst ? [$keptOwn, $mergedOwn] : [$mergedOwn, $keptOwn] as $membership) {
            $this->begin($membership, $membership->is($keptOwn) === $keptRuns ? $runningDay : $endedDay);
        }
        $moved = $this->stored(AccountBillingDay::class)->where('person_id', $merged->id)->sole();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('billing_days')->where('person_id', $merged->id)->count());
        $rows = $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->orderBy('id')->get();
        $this->assertCount(3, $rows, 'Both rows are kept, and a third restates the day.');
        $restated = $rows->last();
        $this->assertInstanceOf(AccountBillingDay::class, $restated);
        $this->assertSame($runningDay, $restated->counted_from);
        $this->assertSame(($keptRuns ? $keptOwn : $mergedOwn)->id, $restated->membership_id);
        $this->assertSame($runningDay, $this->billingDays->forMembership($this->reread($keptOwn))?->countedFrom, 'The running membership\'s day stands.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'accountBillingDay')->where('record_public_id', $moved->public_id)->where('action', 'updated')->count());
    }

    public function test_after_a_merge_of_two_people_with_nothing_running_the_day_of_the_one_paid_for_last_stands(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptOwn = $this->paid($kept, -90, -50);
        $mergedOwn = $this->paid($merged, -70, -35);
        $this->begin($mergedOwn, $this->fixture->day(-70));
        $this->begin($keptOwn, $this->fixture->day(-90));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($this->fixture->day(-70), $this->billingDays->forMembership($this->reread($keptOwn))?->countedFrom, 'The merged one was paid for last.');
    }

    /**
     * Each standing of a membership on the account, its holder's suspension left out, and whether the
     * membership has ended in it.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function standings(): array
    {
        return [
            'in grace' => ['grace', false],
            'in good standing' => ['good', false],
            'lapsed the day before' => ['lapsedYesterday', true],
            'ended long ago, its holder suspended' => ['endedSuspended', true],
        ];
    }

    #[DataProvider('standings')]
    public function test_a_begin_beside_another_membership_of_the_account_keeps_its_day_only_while_it_has_not_ended(string $status, bool $ended): void
    {
        $payer = $this->people->person();
        [$other, $otherDay] = $this->inStanding($payer, $status);
        $membership = $this->paid($payer, 0, 29);
        $this->suspendWhere($status, $payer);

        $begun = $this->begin($membership, $this->fixture->day(0));

        $this->assertSame($ended ? $this->fixture->day(0) : $otherDay, $begun->countedFrom);
        $this->assertSame($membership->id, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->orderByDesc('id')->first()?->membership_id, 'Either way a row names it.');
        $this->assertSame($begun->countedFrom, $this->billingDays->forMembership($this->reread($other))?->countedFrom);
    }

    #[DataProvider('standings')]
    public function test_a_begin_of_the_membership_itself_keeps_its_day_while_it_has_not_ended_and_starts_a_new_one_once_it_has(string $status, bool $ended): void
    {
        $payer = $this->people->person();
        [$membership, $day] = $this->inStanding($payer, $status);
        $this->suspendWhere($status, $payer);
        $rows = $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count();

        $begun = $this->begin($membership, $this->fixture->day(0));

        $this->assertSame($ended ? $this->fixture->day(0) : $day, $begun->countedFrom);
        $this->assertSame($rows + ($ended ? 1 : 0), $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
    }

    /**
     * Each standing of a membership on one side of a merge, and which side.
     *
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function standingsOnASide(): array
    {
        $cases = [];
        foreach (self::standings() as $name => [$status, $ended]) {
            $cases["{$name}, on the record kept"] = [$status, $ended, true];
            $cases["{$name}, on the record merged"] = [$status, $ended, false];
        }

        return $cases;
    }

    #[DataProvider('standingsOnASide')]
    public function test_a_merge_beside_a_running_membership_on_another_day_is_refused_only_while_the_other_has_not_ended(string $status, bool $ended, bool $onKept): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        [$person, $other] = $onKept ? [$kept, $merged] : [$merged, $kept];
        [, $day] = $this->inStanding($person, $status);
        $runningDay = Term::addDays($day, 1);
        $this->begin($this->paid($other, -10, 20), $runningDay);
        $this->suspendWhere($status, $person);

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        if (! $ended) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::BillingDayConflict, $result->code);

            return;
        }
        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');
        $this->assertSame($runningDay, $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->orderByDesc('id')->first()?->counted_from, 'The running membership\'s day stands.');
    }

    public function test_a_suspended_holders_membership_that_ended_long_ago_does_not_refuse_a_merge(): void
    {
        // A worked case: X paid for six months long ago and its holder suspended now; Y running.
        $this->travelTo(CarbonImmutable::parse('2026-11-14 12:00', 'UTC'));
        $kept = $this->people->person();
        $merged = $this->people->person();
        $x = $this->spanned($kept, '2024-01-10', '2024-07-09');
        $this->begin($x, '2024-01-10');
        $y = $this->spanned($merged, '2026-08-20', '2026-12-19');
        $this->begin($y, '2026-08-20');
        $this->suspend($kept);

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');
        $this->assertSame('2026-08-20', $this->billingDays->forMembership($this->reread($x))?->countedFrom, 'The kept account is charged on the day of Y, which runs.');
    }

    public function test_a_begin_or_a_hand_over_beside_a_suspended_holders_ended_membership_starts_its_own_day(): void
    {
        $payer = $this->people->person();
        [$ended] = $this->inStanding($payer, 'endedSuspended');
        [$handedOver] = $this->billedElsewhere(-20, 30, $payer);
        $this->suspend($payer);

        $this->assertSame($this->fixture->day(31), $this->handOver($handedOver)->countedFrom);
        $this->assertSame($this->fixture->day(31), $this->billingDays->forMembership($this->reread($ended))?->countedFrom);
    }

    public function test_a_merge_of_two_running_memberships_billed_on_one_day_of_the_month_counted_from_two_months_succeeds(): void
    {
        // A worked case: counted from two months, both charged on the 15th.
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00', 'UTC'));
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->begin($this->spanned($kept, '2026-03-15', '2026-04-14'), '2026-03-15');
        $this->begin($this->spanned($merged, '2026-01-15', '2026-04-14'), '2026-01-15');

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');
        $day = $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->orderByDesc('id')->first()?->counted_from;
        $this->assertIsString($day);
        $this->assertSame(15, (new BillingDay($day))->dayOfMonth);
    }

    public function test_a_merge_of_two_running_memberships_billed_on_the_31st_and_the_30th_is_refused(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00', 'UTC'));
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->begin($this->spanned($kept, '2026-01-31', '2026-04-29'), '2026-01-31');
        $this->begin($this->spanned($merged, '2025-12-30', '2026-04-29'), '2025-12-30');

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::BillingDayConflict, $result->code, 'They fall together only in February and the months of 30 days.');
    }

    public function test_a_hand_over_answered_another_memberships_day_keeps_it_when_run_again_after_that_one_ended_and_carries_it_to_a_household(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->people->household();
        $running = $this->paid($payer, -10, 20);
        $this->begin($running, $this->fixture->day(-10));
        [$handedOver] = $this->billedElsewhere(-20, 30, $payer);
        $day = $this->fixture->day(-10);
        $this->assertSame($day, $this->handOver($handedOver)->countedFrom);

        $this->travel(60)->days();
        $again = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($this->reread($handedOver))));
        $this->moveTo($handedOver, $household);
        $onHousehold = $this->begin($this->reread($handedOver));

        $this->assertSame($day, $again->countedFrom, 'Its own row names it, so the day it was billed on stays.');
        $this->assertSame($day, $onHousehold->countedFrom, 'Moved to a household, it carries the day.');
        $this->assertSame($day, $this->billingDays->forHousehold($household)?->countedFrom);
    }

    public function test_a_begin_answered_another_memberships_day_keeps_it_when_run_again_after_that_one_ended(): void
    {
        $payer = $this->people->person();
        $running = $this->paid($payer, -10, 20);
        $this->begin($running, $this->fixture->day(-10));
        $membership = $this->paid($payer, 0, 90);
        $day = $this->fixture->day(-10);
        $this->assertSame($day, $this->begin($membership, $this->fixture->day(0))->countedFrom);

        $this->travel(60)->days();
        $again = $this->begin($this->reread($membership), $this->fixture->day(0));

        $this->assertSame($day, $again->countedFrom, 'Months billed on that day are not moved.');
    }

    public function test_a_membership_assigned_without_charge_holds_no_day_for_a_begin_or_a_merge(): void
    {
        $payer = $this->people->person();
        $ended = $this->paid($payer, -100, -70);
        $this->begin($ended, $this->fixture->day(-100));
        $assigned = $this->memberships->assign($payer, $this->fixture->plan(), 'A scholarship.', null, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $assigned);
        $merged = $this->people->person();
        $this->begin($this->paid($merged, -10, 20), $this->fixture->day(-99));

        $result = $this->app->make(PersonMerger::class)->merge($payer, $merged);
        $kept = $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->orderByDesc('id')->first()?->counted_from;
        $other = $this->people->person();
        $otherEnded = $this->paid($other, -100, -70);
        $this->begin($otherEnded, $this->fixture->day(-100));
        $otherAssigned = $this->memberships->assign($other, $this->fixture->plan(), 'A scholarship.', null, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $otherAssigned);
        $begun = $this->begin($this->paid($other, 0, 29), $this->fixture->day(0));

        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');
        $this->assertSame($this->fixture->day(-99), $kept);
        $this->assertSame($this->fixture->day(0), $begun->countedFrom, 'The scholarship was never billed, and holds no ended membership\'s day.');
    }

    public function test_an_accounts_row_written_before_rows_named_a_membership_is_answered_and_named_where_it_can_be_only_one(): void
    {
        // A worked case: the account's only row is counted from a 31st and names nobody.
        $payer = $this->people->person();
        $membership = $this->paid($payer, -10, 20);
        $this->unnamedRow($payer, '2026-01-31');
        $two = $this->people->person();
        $this->paid($two, -10, 20);
        $this->paid($two, -40, -20);
        $ofTwo = $this->unnamedRow($two, '2026-01-31');
        $one = $this->people->person();
        $only = $this->paid($one, -10, 20);
        $ofOne = $this->unnamedRow($one, '2026-01-31');

        $begun = $this->begin($membership, '2027-02-28');
        $named = DB::transaction(fn (): int => $this->billingDays->nameEarlierRows());

        $this->assertSame('2026-01-31', $begun->countedFrom);
        $this->assertSame('2026-01-31', $this->billingDays->forMembership($this->reread($membership))?->countedFrom, 'The account keeps its day.');
        $this->assertGreaterThanOrEqual(1, $named);
        $this->assertSame($only->id, $this->stored(AccountBillingDay::class)->whereKey($ofOne->id)->sole()->membership_id);
        $this->assertNull($this->stored(AccountBillingDay::class)->whereKey($ofTwo->id)->sole()->membership_id, 'An account with two memberships is left as it is.');
    }

    public function test_a_hand_over_run_again_after_a_come_back_answers_the_come_backs_day(): void
    {
        [$membership] = $this->billedElsewhere(-60, -31);
        $this->assertTrue($this->handOver($membership)->isOn($this->fixture->day(-30)), 'Handed over, it is next charged the day after its paid-through day.');
        $back = $this->begin($this->reread($membership), $this->fixture->day(0));

        $again = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($this->reread($membership))));

        $this->assertSame($this->fixture->day(0), $back->countedFrom, 'Lapsed since the hand-over, the member comes back on a new day.');
        $this->assertSame($this->fixture->day(0), $again->countedFrom);
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_a_billing_day_is_written_through_the_audit_path(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->begin($membership, $this->fixture->day(-3));

        $row = $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->sole();
        $this->assertSame(PublicId::LENGTH, strlen($row->public_id));
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'accountBillingDay')->where('record_public_id', $row->public_id)->where('action', 'created')->count());
    }

    public function test_a_begin_rolled_back_with_the_change_around_it_leaves_no_row(): void
    {
        $membership = $this->fixture->inGoodStanding();

        try {
            DB::transaction(function () use ($membership): void {
                $this->assertDay($this->billingDays->begin($membership, $this->fixture->day(0)));

                throw new \RuntimeException('The change around it failed.');
            });
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
        $this->assertNull($this->billingDays->forMembership($membership));
    }

    /**
     * Begin a membership's day inside a transaction of its own, as the paid term's would be, and give it.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?string  $day  The term's first day; today when null.
     */
    private function begin(Membership $membership, ?string $day = null): BillingDay
    {
        return $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $day)));
    }

    /**
     * A membership of a person in a standing, its holder's suspension left out, begun on the account
     * at its span's first day; the suspension of the holder is the caller's, after what it builds
     * ({@see suspendWhere()}). Its standing now, as a membership, is asserted, so each case stands
     * where it says.
     *
     * @param  Person  $payer  Who holds and pays for it.
     * @param  string  $status  `good`, `grace`, `lapsedYesterday` or `endedSuspended`.
     * @return array{0: Membership, 1: string} The membership, and the day it was begun on.
     */
    private function inStanding(Person $payer, string $status): array
    {
        [$from, $through, $expected] = match ($status) {
            'grace' => [-33, -3, MembershipStatus::Grace],
            'good' => [-10, 20, MembershipStatus::Good],
            'lapsedYesterday' => [-46, -16, MembershipStatus::Lapsed],
            'endedSuspended' => [-91, -61, MembershipStatus::Lapsed],
            default => throw new \LogicException("No such standing: {$status}."),
        };
        $membership = $this->paid($payer, $from, $through);
        $day = $this->fixture->day($from);
        $this->begin($membership, $day);
        $statuses = $this->app->make(MembershipStatuses::class);
        $days = $this->app->make(MembershipDays::class);
        $this->assertSame($expected, $statuses->getOwnStatusesAt([$membership], $days->now())[$membership->id]);
        if ($status === 'lapsedYesterday') {
            $this->assertSame(MembershipStatus::Grace, $statuses->getOwnStatusesAt([$membership], $days->momentOf($this->fixture->day(-2)))[$membership->id], 'The day before yesterday it was in grace.');
            $this->assertSame(MembershipStatus::Lapsed, $statuses->getOwnStatusesAt([$membership], $days->momentOf($this->fixture->day(-1)))[$membership->id]);
        }

        return [$membership, $day];
    }

    /**
     * Suspend the holder where the standing is the one of a suspended holder, and check the membership
     * then reads as suspended, which is not whether it has ended.
     *
     * @param  string  $status  The standing built.
     * @param  Person  $payer  The holder.
     */
    private function suspendWhere(string $status, Person $payer): void
    {
        if ($status === 'endedSuspended') {
            $this->suspend($payer);
        }
    }

    /**
     * Suspend a person until lifted.
     *
     * @param  Person  $person  The person.
     */
    private function suspend(Person $person): void
    {
        $this->assertInstanceOf(Suspension::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'Left the shop open.', ActedBy::person($this->people->person())));
    }

    /**
     * A membership of one person billed here, with one paid span between two days.
     *
     * @param  Person  $holder  Who holds and pays for it.
     * @param  string  $from  The span's first day, `Y-m-d`.
     * @param  string  $through  Its last paid day, `Y-m-d`.
     */
    private function spanned(Person $holder, string $from, string $through): Membership
    {
        $membership = $this->memberships->create(new NewMembership($holder, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $from, $through, MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A row of a person's account as one written before rows named their membership, through its audit
     * path.
     *
     * @param  Person  $person  Whose account it is.
     * @param  string  $day  The day it is counted from, `Y-m-d`.
     */
    private function unnamedRow(Person $person, string $day): AccountBillingDay
    {
        return DB::transaction(function () use ($person, $day): AccountBillingDay {
            $row = new AccountBillingDay(['person_id' => $person->id, 'household_id' => null, 'membership_id' => null, 'counted_from' => $day]);
            $row->save();

            return $row;
        });
    }

    /**
     * Hand a source-billed membership over, in one transaction with the change of biller, and give the
     * day written.
     *
     * @param  Membership  $membership  The membership.
     */
    private function handOver(Membership $membership): BillingDay
    {
        return DB::transaction(function () use ($membership): BillingDay {
            $day = $this->assertDay($this->billingDays->takeOver($membership));
            $this->memberships->changeBiller($membership, MembershipBiller::Here);

            return $day;
        });
    }

    /**
     * A membership of one person billed here, with one paid span, from and to days counted from today.
     *
     * @param  Person  $holder  Who holds it.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     * @param  ?Person  $payer  Who pays; the holder when null.
     */
    private function paid(Person $holder, int $from, int $through, ?Person $payer = null): Membership
    {
        $membership = $this->memberships->create(new NewMembership($holder, $this->fixture->plan(), payer: $payer));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A membership the import source bills, with one paid span the import recorded.
     *
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     * @param  ?Person  $holder  Who holds and pays for it; a new person when null.
     * @return array{0: Membership, 1: MembershipPeriod}
     */
    private function billedElsewhere(int $from, int $through, ?Person $holder = null): array
    {
        $holder ??= $this->people->person();
        $plan = $this->fixture->plan();

        return $this->actors->actingAs(self::importActor(), function () use ($holder, $plan, $from, $through): array {
            $membership = $this->memberships->create(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $period = $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Import);
            $this->assertInstanceOf(MembershipPeriod::class, $period);

            return [$membership, $period];
        });
    }

    /**
     * Move a membership onto a household's account, or back to its payer's with null.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?Household  $household  The household; null for none.
     */
    private function moveTo(Membership $membership, ?Household $household): void
    {
        DB::transaction(function () use ($membership, $household): void {
            $stored = $this->reread($membership);
            $stored->household_id = $household?->id;
            $stored->save();
        });
    }

    /**
     * A second connection to the run's database, standing for another process.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Assert an answer is a billing day, and give it.
     *
     * @param  BillingDay|Refusal  $result  What the service answered.
     */
    private function assertDay(BillingDay|Refusal $result): BillingDay
    {
        $this->assertInstanceOf(BillingDay::class, $result, $result instanceof Refusal ? $result->devMessage : '');

        return $result;
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  BillingDay|Refusal  $result  The answer.
     */
    private function assertRefusal(RefusalCode $code, BillingDay|Refusal $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }

    /**
     * A membership read again.
     *
     * @param  Membership  $membership  The membership.
     */
    private function reread(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->sole();
    }
}
