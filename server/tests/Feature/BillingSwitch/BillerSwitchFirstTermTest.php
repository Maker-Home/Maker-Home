<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\Memberships\PlanService;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;

/**
 * What a row of the list of the move off the import source says a switch would lead to (docs/design.md
 * MIG-14, MIG-17, PAY-8, PAY-13, PAY-33), with the clock stopped: the day its first term here falls due
 * and whether the next run bills it, the billing day the switch then writes, whether that term is billed
 * short into step with another membership running here, and how it is paid, each way the billing
 * schedule decides it; where the run would bill nothing, as for a membership that lapsed, one a
 * subscription holds or one that does not renew, the row says so, and a switch and a run then bill
 * nothing. A row billed here, or one with no last paid day, says none, and the answer of
 * setting the biller carries it.
 */
final class BillerSwitchFirstTermTest extends BillingSwitchTestCase
{
    public function test_each_way_the_first_term_is_paid_is_on_its_row(): void
    {
        $today = $this->billingToday();
        $paidThrough = MembershipTermDays::after($today, 3);
        $saved = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), $paidThrough);
        $none = $this->fromSource($this->payer(null), MembershipTermDays::monthBefore($today), $paidThrough);
        $byInvoice = $this->fromSource($this->payer(null), MembershipTermDays::monthBefore($today), $paidThrough);
        $this->app->make(RenewalsByInvoice::class)->change($byInvoice, true);
        $legacyPayer = $this->payer();
        $legacy = $this->fromSource($legacyPayer, MembershipTermDays::monthBefore($today), $paidThrough);
        $this->heldBySubscription($legacyPayer, $legacy);
        $ending = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->asImport(fn (): Membership|Refusal => $this->app->make(MembershipRepository::class)->endFromImport($ending, MembershipTermDays::after($today, -1)));

        $rows = $this->rowsOf([$saved, $none, $byInvoice, $legacy, $ending]);

        $this->assertSame(['savedMethod', 'noSavedMethod', 'invoice', 'subscription', 'notRenewed'], array_map(static fn (array $row): string => $row['firstTerm']['paidBy'], $rows));
    }

    public function test_a_membership_lapsed_past_its_grace_says_it_lapsed_and_the_run_after_the_switch_bills_nothing(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::after($today, -70), MembershipTermDays::after($today, -40));

        $this->assertRowIsWhatTheRunDoes($payer, $membership, 'lapsed');
    }

    public function test_a_membership_on_a_plan_with_no_grace_paid_through_two_days_ago_says_it_lapsed_and_the_run_after_the_switch_bills_nothing(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::after($today, -32), MembershipTermDays::after($today, -2), plan: $this->noGrace());

        $this->assertRowIsWhatTheRunDoes($payer, $membership, 'lapsed');
    }

    public function test_a_membership_a_subscription_holds_with_the_day_passed_is_not_billed_at_the_next_run_nor_by_the_run_after_the_switch(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->heldBySubscription($payer, $membership);

        $this->assertRowIsWhatTheRunDoes($payer, $membership, 'subscription');
    }

    public function test_a_membership_that_does_not_renew_with_the_day_passed_is_not_billed_at_the_next_run_nor_by_the_run_after_the_switch(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::after($today, -32), MembershipTermDays::after($today, -2));
        $this->asImport(fn (): Membership|Refusal => $this->app->make(MembershipRepository::class)->endFromImport($membership, MembershipTermDays::after($today, -2)));

        $this->assertRowIsWhatTheRunDoes($payer, $membership, 'notRenewed');
    }

    public function test_a_row_paid_through_today_is_billed_later_and_one_paid_through_yesterday_by_the_next_run(): void
    {
        $today = $this->billingToday();
        $throughToday = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), $today);
        $throughYesterday = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $tomorrow = MembershipTermDays::after($today, 1);

        [$later, $passed] = $this->rowsOf([$throughToday, $throughYesterday]);

        $this->assertSame(['dueOn' => $tomorrow, 'billedAtNextRun' => false, 'billingDay' => $tomorrow, 'prorated' => false, 'paidBy' => 'savedMethod'], $later['firstTerm'], 'The day paid through is still paid.');
        $this->assertSame(['dueOn' => $today, 'billedAtNextRun' => true, 'billingDay' => MembershipTermDays::monthBefore($today), 'prorated' => false, 'paidBy' => 'savedMethod'], $passed['firstTerm'], 'Counted from the span\'s first day, which gives the same billing day.');
    }

    public function test_beside_another_membership_running_here_the_first_term_is_billed_short_to_the_accounts_billing_day_the_switch_writes(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::after($today, -5), MembershipTermDays::after(MembershipTermDays::after($today, -5), 29));
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));

        $firstTerm = $this->rowsOf([$membership])[0]['firstTerm'];

        $this->assertSame([MembershipTermDays::after($today, 4), MembershipTermDays::after($today, -5), true], [$firstTerm['dueOn'], $firstTerm['billingDay'], $firstTerm['prorated']]);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200)->assertJsonPath('firstTerm', null);
        $this->assertSame($firstTerm['billingDay'], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->sole()->counted_from, 'The switch writes the day the row read.');
    }

    public function test_a_row_billed_here_or_with_no_last_paid_day_says_no_first_term_and_the_answer_of_setting_the_biller_carries_it(): void
    {
        $today = $this->billingToday();
        $switched = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));
        $this->switchAsAdmin($switched, MembershipBiller::Here)->assertStatus(200);
        $noDay = $this->fromSource($this->payer(), $today, null);
        $stays = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));

        [$here, $none] = $this->rowsOf([$switched, $noDay]);

        $this->assertNull($here['firstTerm'], 'Its first charge speaks.');
        $this->assertNull($none['firstTerm'], 'A switch of it is refused.');
        $this->switchAsAdmin($stays, MembershipBiller::ImportSource)->assertStatus(200)
            ->assertJsonPath('firstTerm.dueOn', MembershipTermDays::after($today, 4))->assertJsonPath('firstTerm.paidBy', 'savedMethod');
    }

    /**
     * Assert a row's first term is paid one way and says the next run does not bill it, then switch it and
     * run the billing schedule, and assert the run raised nothing for its payer, as the row said.
     *
     * @param  Person  $payer  Who pays for it.
     * @param  Membership  $membership  The membership the source bills.
     * @param  string  $paidBy  How the row says its first term is paid.
     */
    private function assertRowIsWhatTheRunDoes(Person $payer, Membership $membership, string $paidBy): void
    {
        $firstTerm = $this->rowsOf([$membership])[0]['firstTerm'];
        $this->assertSame([$paidBy, false], [$firstTerm['paidBy'], $firstTerm['billedAtNextRun']]);
        $this->assertLessThanOrEqual($this->today(), $firstTerm['dueOn'], 'The day has passed.');

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->runSchedule();

        $this->assertSame([], $this->renewals($payer), 'The run after the switch bills nothing, as the row said.');
    }

    /**
     * Have a subscription at the payment company hold a membership's renewal, as an import records it.
     *
     * @param  Person  $payer  Who pays for it.
     * @param  Membership  $membership  The membership.
     */
    private function heldBySubscription(Person $payer, Membership $membership): void
    {
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($payer, $membership): mixed {
            $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction(LegacySubscriptions::personLock($payer->id), 0));

            return $this->app->make(LegacySubscriptions::class)->recordFromImport($this->plugin->recordId ?? 0, $payer, $membership, 'sub-'.$this->ids->next()->value, null);
        }));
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

    /**
     * The rows of some memberships, in the order given, as an admin who may switch is given the list.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(array $memberships): array
    {
        [, $as] = $this->signedIn(self::SWITCHES);
        $rows = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/billerSwitches?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $rows[(string) $item['membership']['id']] = $item;
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return array_map(static fn (Membership $membership): array => $rows[$membership->public_id], $memberships);
    }
}
