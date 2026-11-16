<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\People\PersonMerger;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingRunRows;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Seams\DueItemSources;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * How the billing part is joined to the rest (docs/design.md PAY-33, MEM-14): it is the source of the
 * membership's terms, the handler of a paid one and the follow-up of a renewal's charge, as the part registers them
 * when it boots; a term that does not start on its account's billing day is billed up to that
 * day, so it falls into step; and a merge moves the merged person's rows of the runs to the person kept.
 */
final class BillingPartsTest extends MembershipsTestCase
{
    public function test_the_part_registers_the_membership_s_source_its_handler_and_the_follow_up_of_a_renewal(): void
    {
        $this->assertContains(InvoiceLineType::MembershipTerm, $this->app->make(DueItemSources::class)->types());
        $this->assertContains(PaymentsChargeOrigin::Renewal, $this->app->make(ChargeFollowUps::class)->origins());
        $this->assertInstanceOf(MembershipTermPaid::class, $this->app->make(PaidLineHandlers::class)->of(InvoiceLineType::MembershipTerm));
    }

    public function test_a_term_that_does_not_start_on_its_account_s_billing_day_is_billed_up_to_that_day(): void
    {
        $membership = $this->fixture->inGoodStanding();
        DB::transaction(function () use ($membership): void {
            $this->assertInstanceOf(BillingDay::class, $this->app->make(BillingDays::class)->begin($membership, $this->fixture->day(-5)));
        });
        $due = $this->app->make(MembershipDueItems::class);
        $from = $this->fixture->day(21);
        $payer = $due->payerOf($membership);
        $plan = $due->planFor($membership, $from);
        $this->assertSame(PlanTerm::Monthly, $plan->term);

        $items = $this->app->make(BillingSchedule::class)->itemsDue($payer->public_id, $from, MembershipBiller::Here);

        $this->assertCount(1, $items);
        $billingDay = new BillingDay($this->fixture->day(-5));
        $term = new Term($billingDay, PlanTerm::Monthly, $billingDay->onOrBefore($from));
        $this->assertSame([$from, $term->lastDay], [$items[0]->term?->startsOn, $items[0]->term?->endsOn]);
        $this->assertEquals(Proration::partTerm($term, $from, $plan->price())->amount, $items[0]->amount, 'A term out of step is priced by the day up to the next billing day.');
        $this->assertLessThan($plan->price_amount, $items[0]->amount->amount);
    }

    public function test_a_merge_moves_the_merged_person_s_run_rows_to_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $rows = $this->app->make(BillingRunRows::class);
        $rows->write($this->fixture->day(0), $merged, BillingRunOutcome::LeftOut, null, null, 'Held.');
        $rows->write($this->fixture->day(1), $merged, BillingRunOutcome::LeftOut, null, null, 'Held.');
        $rows->write($this->fixture->day(1), $kept, BillingRunOutcome::LeftOut, null, null, 'Held too.');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('billing_run_rows')->where('payer_person_id', $merged->id)->count());
        $this->assertSame([$this->fixture->day(0) => 'Held.', $this->fixture->day(1) => 'Held too.'], DB::table('billing_run_rows')->where('payer_person_id', $kept->id)->orderBy('on_day')->pluck('words', 'on_day')->all());
    }

    public function test_a_row_that_says_what_was_held_never_takes_the_place_of_one_that_says_what_was_done(): void
    {
        $payer = $this->people->person();
        $rows = $this->app->make(BillingRunRows::class);
        $day = $this->fixture->day(0);

        $rows->write($day, $payer, BillingRunOutcome::Charged, null, null, 'Charged.');
        $rows->write($day, $payer, BillingRunOutcome::LeftOut, null, null, 'Held.');
        $this->assertSame(BillingRunOutcome::Charged, $rows->of($day, $payer));
        $rows->write($day, $payer, BillingRunOutcome::NotInvoiced, null, null, 'Refused.');
        $this->assertSame(BillingRunOutcome::NotInvoiced, $rows->of($day, $payer));
        $this->assertSame(1, DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->count());
    }
}
