<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * Each account's billing day (docs/design.md PAY-33, PAY-29, R186, R245; the plan's decision 29): begun
 * once at the first paid term here, a household's kept by the household through a change of payer, a
 * new one for a member who comes back, a source-billed account's read from the mirror by its latest
 * correction, the hand-over writing it from the same day, and a merge leaving no row on the person
 * merged away. Every write goes through the audit path.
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

        $first = $this->billingDays->begin($membership, $this->fixture->day(-5));
        $second = $this->billingDays->begin($membership, $this->fixture->day(0));

        $this->assertInstanceOf(BillingDay::class, $first);
        $this->assertInstanceOf(BillingDay::class, $second);
        $this->assertSame($this->fixture->day(-5), $second->countedFrom, 'An account that has a day keeps it.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
        $this->assertSame($this->fixture->day(-5), $this->billingDays->forMembership($membership)?->countedFrom);
        $holder = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $this->assertSame($this->fixture->day(-5), $this->billingDays->forPayer($holder)?->countedFrom);
    }

    public function test_a_day_begun_with_none_given_is_today(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->assertSame($this->fixture->day(0), $this->assertDay($this->billingDays->begin($membership))->countedFrom);
    }

    public function test_an_account_with_no_day_begun_answers_none_and_reading_writes_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $nobody = $this->people->person();
        $entries = $this->auditEntries();

        $this->assertNull($this->billingDays->forMembership($membership));
        $this->assertNull($this->billingDays->forPayer($nobody));
        $this->assertSame($entries, $this->auditEntries());
    }

    public function test_a_households_day_stays_when_its_payer_changes_and_the_new_payer_is_answered_it(): void
    {
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        $this->assertDay($this->billingDays->begin($membership, $this->fixture->day(-10)));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count());
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->count(), 'A household\'s day is the household\'s, not its payer\'s.');
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forPayer($payer)?->countedFrom);

        $this->assertTrue($this->app->make(Households::class)->changePayer($household, $adult));

        $this->assertSame($this->fixture->day(-10), $this->billingDays->forPayer($adult)?->countedFrom, 'The new payer is charged on the household\'s day.');
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forHousehold($household)?->countedFrom);
        $this->assertSame($this->fixture->day(-10), $this->billingDays->forMembership($this->reread($membership))?->countedFrom);
        $this->assertNull($this->billingDays->forPayer($payer), 'Who paid before pays for no account now.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count(), 'A change of payer moves no row.');
    }

    public function test_a_source_billed_accounts_day_is_the_day_after_the_mirrors_paid_through_day_and_follows_a_correction(): void
    {
        [$membership, $period] = $this->billedElsewhere(-20, 30);
        $holder = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();

        $this->assertSame($this->fixture->day(31), $this->billingDays->forMembership($membership)?->countedFrom);
        $this->assertSame($this->fixture->day(31), $this->billingDays->forPayer($holder)?->countedFrom);

        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(10), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);

        $this->assertSame($this->fixture->day(11), $this->billingDays->forMembership($membership)?->countedFrom, 'The day after the corrected one, never the span\'s own column.');
        $this->assertSame($this->fixture->day(11), $this->billingDays->forPayer($holder)?->countedFrom);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $holder->id)->count(), 'No row is kept for what the source bills.');
    }

    public function test_a_source_billed_membership_with_no_paid_span_has_no_day(): void
    {
        $membership = $this->actors->actingAs(self::importActor(), fn (): Membership|Refusal => $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource)));
        $this->assertInstanceOf(Membership::class, $membership);

        $this->assertNull($this->billingDays->forMembership($membership));
        $this->assertRefusal(RefusalCode::Malformed, $this->billingDays->takeOver($membership));
    }

    public function test_no_day_is_begun_here_for_a_membership_the_source_bills(): void
    {
        [$membership] = $this->billedElsewhere(-20, 30);

        $this->assertRefusal(RefusalCode::InChargeElsewhere, $this->billingDays->begin($membership, $this->fixture->day(0)));
        $this->assertRefusal(RefusalCode::InChargeElsewhere, $this->billingDays->beginAgain($membership, $this->fixture->day(0)));
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count());
    }

    public function test_the_hand_over_writes_the_day_from_the_mirror_once_and_the_first_charge_here_falls_on_it(): void
    {
        [$membership, $period] = $this->billedElsewhere(-20, 30);
        $correction = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriodCorrection|Refusal => $this->memberships->correctPeriod($period, $this->fixture->day(12), MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);

        DB::transaction(function () use ($membership): void {
            $this->assertSame($this->fixture->day(13), $this->assertDay($this->billingDays->takeOver($membership))->countedFrom);
            $this->memberships->changeBiller($membership, MembershipBiller::Here);
        });
        $this->assertSame($this->fixture->day(13), $this->assertDay($this->billingDays->takeOver($this->reread($membership)))->countedFrom);

        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'Handed over twice, one row.');
        $this->assertSame($this->fixture->day(13), $this->billingDays->forMembership($this->reread($membership))?->countedFrom, 'Billed here, the row is read.');
    }

    public function test_a_member_who_comes_back_after_an_end_starts_a_new_billing_day_that_day(): void
    {
        $membership = $this->fixture->lapsed();
        $this->assertDay($this->billingDays->begin($membership, $this->fixture->day(-90)));

        $back = $this->billingDays->beginAgain($membership, $this->fixture->day(0));
        $again = $this->billingDays->beginAgain($membership, $this->fixture->day(0));

        $this->assertSame($this->fixture->day(0), $this->assertDay($back)->countedFrom);
        $this->assertSame($this->fixture->day(0), $this->assertDay($again)->countedFrom);
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $membership->payer_person_id)->count(), 'The first day stays, and the same day asked twice is one row.');
        $this->assertSame($this->fixture->day(0), $this->billingDays->forMembership($membership)?->countedFrom);
        $this->assertSame($this->fixture->day(0), $this->assertDay($this->billingDays->begin($membership, $this->fixture->day(5)))->countedFrom, 'Begin answers the day the account has.');
        $refused = $this->billingDays->beginAgain($membership, $this->fixture->day(-1));
        $this->assertRefusal(RefusalCode::Malformed, $refused);
        $this->assertArrayHasKey('day', $refused instanceof Refusal ? $refused->fields : []);
    }

    public function test_after_two_people_are_merged_no_row_names_the_person_merged_away(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptOwn = $this->fixture->inGoodStanding(holder: $kept);
        $mergedOwn = $this->fixture->inGoodStanding(holder: $merged);
        $this->assertDay($this->billingDays->begin($keptOwn, $this->fixture->day(-20)));
        $this->assertDay($this->billingDays->begin($mergedOwn, $this->fixture->day(-40)));
        $moved = $this->stored(AccountBillingDay::class)->where('person_id', $merged->id)->sole();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('billing_days')->where('person_id', $merged->id)->count());
        $this->assertSame(2, $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->count(), 'Both rows are kept.');
        $this->assertSame($this->fixture->day(-40), $this->billingDays->forPayer($kept)?->countedFrom, 'The newer row is the kept account\'s day.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'accountBillingDay')->where('record_public_id', $moved->public_id)->where('action', 'updated')->count());
    }

    public function test_a_billing_day_is_written_through_the_audit_path(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->assertDay($this->billingDays->begin($membership, $this->fixture->day(-3)));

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
     * A membership the import source bills, with one paid span the import recorded.
     *
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     * @return array{0: Membership, 1: MembershipPeriod}
     */
    private function billedElsewhere(int $from, int $through): array
    {
        $holder = $this->people->person();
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
