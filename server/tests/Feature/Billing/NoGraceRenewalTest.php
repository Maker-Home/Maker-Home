<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Services\Memberships\PlanService;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A term is invoiced on the day it falls due, whatever the plan's grace (docs/design.md PAY-6, PAY-7): a
 * plan with no grace is renewed on its due day, though its membership lapsed that morning; and a term not
 * invoiced before its membership lapsed is written to the billing run as left out, once, under the day it
 * fell due, and is never invoiced by a later run.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class NoGraceRenewalTest extends BillingTestCase
{
    public function test_a_plan_with_no_grace_is_invoiced_and_charged_on_the_due_day(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->noGrace(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay($due);
        $this->runHour();

        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('person_id', $payer->id)->sole()->state);
    }

    #[Group('slow')]
    public function test_a_term_not_invoiced_before_its_membership_lapsed_is_left_out_once(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->noGrace(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);

        foreach ([1, 2, 3] as $late) {
            $this->onDay(MembershipTermDays::after($due, $late));
            $this->runHour();
        }

        $this->assertCount(0, $this->renewals($payer), 'A term past its lapse is not invoiced.');
        $rows = DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->get(['on_day', 'outcome', 'words'])->all();
        $this->assertCount(1, $rows, 'It is written once.');
        $this->assertSame([$due, BillingRunOutcome::LeftOut->value, 'Its membership lapsed before this term was invoiced, so it is not invoiced.'], [(string) $rows[0]->on_day, $rows[0]->outcome, $rows[0]->words]);
    }

    /**
     * A monthly plan for one person with no grace.
     */
    private function noGrace(): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(2500, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 0,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }
}
