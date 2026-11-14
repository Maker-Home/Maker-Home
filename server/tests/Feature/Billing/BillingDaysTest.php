<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\Billing\BillingAccount;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * Each account's billing day (docs/design.md PAY-33, PAY-29, PAY-44, R186, R245; the plan's decision
 * 29): begun once at the first paid term here, inside that term's transaction, and never moved by
 * another membership of the account; a household's kept by the household through a change of payer; a
 * new one for a member who comes back, after the last day paid for; one carried across with a membership
 * moved between accounts; a source-billed account's read from the mirror by its latest correction, the
 * hand-over writing it from the same day once, from the span's own first day where that is the day the
 * source bills on; and a merge that keeps the day of the record whose membership runs, whatever order the
 * rows were written in, and refuses two that run on different days. Every write goes through the audit
 * path. Days are counted from today, and where a rule needs a short month or a 31st, the next one from
 * the clock.
 */
final class BillingDaysTest extends MembershipsTestCase
{
    private BillingDays $billingDays;

    private Memberships $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->billingDays = $this->app->make(BillingDays::class);
        $this->memberships = $this->app->make(Memberships::class);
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
        $day = $this->next31stBeforeAShortMonth();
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
            'beginAgain' => fn (): BillingDay|Refusal => $this->billingDays->beginAgain($membership, $this->fixture->day(0)),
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

        $this->assertTrue($this->app->make(Households::class)->changePayer($household, $adult));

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

    public function test_a_source_billed_membership_with_no_paid_span_has_no_day(): void
    {
        $membership = $this->actors->actingAs(self::importActor(), fn (): Membership|Refusal => $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource)));
        $this->assertInstanceOf(Membership::class, $membership);

        $this->assertNull($this->billingDays->forMembership($membership));
        $this->assertRefusal(RefusalCode::Malformed, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($membership)));
    }

    public function test_no_day_is_begun_here_for_a_membership_the_source_bills(): void
    {
        [$membership] = $this->billedElsewhere(-20, 30);

        $this->assertRefusal(RefusalCode::InChargeElsewhere, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $this->fixture->day(0))));
        $this->assertRefusal(RefusalCode::InChargeElsewhere, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($membership, $this->fixture->day(0))));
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
            $membership = $this->memberships->open(new NewMembership($payer, $this->fixture->plan(4), household: $household, billedBy: MembershipBiller::ImportSource));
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
        $this->assertSame($this->fixture->day(-10), $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($lapsed, $this->fixture->day(0))))->countedFrom);

        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count());
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forMembership($this->reread($running))?->countedFrom);
    }

    public function test_a_hand_over_run_again_after_a_term_paid_here_keeps_a_day_counted_from_the_31st(): void
    {
        $year = $this->nextYear(leap: false);
        $payer = $this->people->person();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($payer, $year): Membership {
            $membership = $this->memberships->open(new NewMembership($payer, $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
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
        $year = $this->nextYear($leap);
        $february = $leap ? 29 : 28;
        $chargedInFebruary = sprintf('%04d-02-%02d', $year, min($dayOfMonth, $february));
        $payer = $this->people->person();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($payer, $year, $dayOfMonth, $chargedInFebruary): Membership {
            $membership = $this->memberships->open(new NewMembership($payer, $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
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

        $back = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($membership, $this->fixture->day(0))));
        $again = $this->assertDay(DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($membership, $this->fixture->day(0))));

        $this->assertSame($this->fixture->day(0), $back->countedFrom);
        $this->assertSame($this->fixture->day(0), $again->countedFrom);
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'The first day stays, and the same day asked twice is one row.');
        $this->assertSame($this->fixture->day(0), $this->billingDays->forMembership($membership)?->countedFrom);
        $this->assertSame($this->fixture->day(0), $this->begin($membership, $this->fixture->day(5))->countedFrom, 'Begin answers the day the account has.');
        foreach ([-30, -31] as $paidFor) {
            $refused = DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($membership, $this->fixture->day($paidFor)));
            $this->assertRefusal(RefusalCode::Malformed, $refused);
            $this->assertArrayHasKey('day', $refused instanceof Refusal ? $refused->fields : []);
        }
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_a_come_back_before_a_handed_over_day_that_lies_ahead_starts_that_day(): void
    {
        [$membership, $period] = $this->billedElsewhere(-100, 279);
        $handedOver = $this->handOver($membership);
        $this->assertSame($this->fixture->day(280), $handedOver->countedFrom, 'A yearly member handed over is next charged months ahead.');
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $this->memberships->correctPeriod($period, $this->fixture->day(-5), MembershipWriter::Payment), 'Ended early.');

        $refused = DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($this->reread($membership), $this->fixture->day(-5)));
        $back = DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->beginAgain($this->reread($membership), $this->fixture->day(0)));

        $this->assertRefusal(RefusalCode::Malformed, $refused);
        $this->assertSame($this->fixture->day(0), $this->assertDay($back)->countedFrom);
        $this->assertSame($this->fixture->day(0), $this->billingDays->forMembership($this->reread($membership))?->countedFrom);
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

        // The memberships part cannot yet move a membership between accounts (a later package's plan
        // change does): its record is changed here through its audit path, as that change will.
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
            $answer = DB::transaction(fn (): BillingDay|Refusal => $shortWait->begin($membership, $this->fixture->day(0)));
        } finally {
            $other->exec('SELECT pg_advisory_unlock_all()');
        }

        $this->assertRefusal(RefusalCode::Unavailable, $answer);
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
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'accountBillingDay')->where('record_public_id', $moved->public_id)->where('action', 'updated')->count());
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

    public function test_a_billing_day_is_written_through_the_audit_path(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->begin($membership, $this->fixture->day(-3));

        $row = $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->sole();
        $this->assertSame(22, strlen($row->public_id));
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'accountBillingDay')->where('record_public_id', $row->public_id)->where('action', 'created')->count());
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
        $membership = $this->memberships->open(new NewMembership($holder, $this->fixture->plan(), payer: $payer));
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
            $membership = $this->memberships->open(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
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
     * The first year after the clock's that is a leap year, or that is not.
     *
     * @param  bool  $leap  Whether a leap year is wanted.
     */
    private function nextYear(bool $leap): int
    {
        $year = (int) CarbonImmutable::now('UTC')->format('Y') + 1;
        while (checkdate(2, 29, $year) !== $leap) {
            $year++;
        }

        return $year;
    }

    /**
     * The next 31st from the clock whose following month is shorter, `Y-m-d`.
     */
    private function next31stBeforeAShortMonth(): string
    {
        $month = CarbonImmutable::now('UTC')->startOfMonth()->addMonth();
        while ($month->daysInMonth !== 31 || $month->addMonth()->daysInMonth === 31) {
            $month = $month->addMonth();
        }

        return $month->format('Y-m-31');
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
     * @param  BillingDay|Refusal  $answer  What the service answered.
     */
    private function assertDay(BillingDay|Refusal $answer): BillingDay
    {
        $this->assertInstanceOf(BillingDay::class, $answer, $answer instanceof Refusal ? $answer->devMessage : '');

        return $answer;
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  BillingDay|Refusal  $answer  The answer.
     */
    private function assertRefusal(RefusalCode $code, BillingDay|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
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
