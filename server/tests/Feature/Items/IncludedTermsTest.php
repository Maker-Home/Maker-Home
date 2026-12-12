<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\RecurringItem;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Services\Items\ExpiredItemsTaskList;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * On each due day an included holding is covered again or not (docs/design.md SVC-11, SVC-3, SVC-4): the
 * hourly job covers it again where there is room, once however often it runs, and picks up a day it
 * missed within the grace; a paid holding whose holder now has room is covered and never billed, whichever
 * of the job and the billing schedule runs first; a holding moved to a plan without the row is not
 * covered and never billed, its holder is told once, and it goes to grace, expires and stands in the
 * queue; a holder on the plan in grace is told nothing and is covered from the due day once paid again;
 * and a row lowered below what is held keeps the earliest covered.
 */
final class IncludedTermsTest extends IncludedUnitsTestCase
{
    public function test_the_job_covers_an_included_holding_again_once_and_picks_up_a_day_it_missed_within_the_grace(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member, $membership] = $this->onPlan($plan);
        $onTime = $this->take($member, $item)->holding;
        $late = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $onTime);
        $this->assertInstanceOf(RecurringItem::class, $late);
        $this->paidAgain($membership, 50, 21);
        $this->forgetQueuedJobs();

        $this->onDay(21);
        $this->writer()->end($late);
        $this->cover();
        $this->cover();

        $periods = $this->periodsOf($onTime);
        $this->assertCount(2, $periods, 'Run twice, it writes once.');
        $this->assertSame([$this->dayOf(21), $this->dayOf(50)], [$periods[1]->starts_on, $periods[1]->ends_on], 'Covered from its due day to the membership\'s last paid day.');
        $this->assertSame($periods[0]->item_included_unit_id, $periods[1]->item_included_unit_id);
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.renewed', $onTime->public_id), 'Announced as renewed, as a paid term is.');
        $this->assertCount(1, $this->periodsOf($late), 'A holding asked to end is not covered again.');

        $missed = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $missed);
        $this->assertSame($this->dayOf(50), $this->paidThroughOf($missed));
        $this->paidAgain($membership, 80, 51);
        $this->onDay(55);
        $this->cover();

        $this->assertSame([$this->dayOf(51), $this->dayOf(80)], [$this->periodsOf($missed)[1]->starts_on, $this->periodsOf($missed)[1]->ends_on], 'A day missed is picked up within the grace, from the due day.');
    }

    public function test_a_paid_holding_whose_holder_now_has_room_is_covered_and_never_billed_whichever_runs_first(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->items->item(yearly: 6000, monthly: 600);
        $this->items->unit($item);
        $this->items->unit($item);
        $term = $this->items->term($item, PlanTerm::Monthly);
        [$scheduleFirst, $first] = $this->onPlan($plan);
        [$jobFirst, $second] = $this->onPlan($plan);
        $holdings = [];
        foreach ([$scheduleFirst, $jobFirst] as $member) {
            $taken = $this->holdings->taken($member, $term);
            $this->assertNotNull($taken->charge, 'Paid as any take while the item includes nothing.');
            $holdings[] = $taken->holding;
        }
        $this->work();
        $this->paidAgain($first, 90, 21);
        $this->paidAgain($second, 90, 21);
        $this->setIncluded($item, [$plan->public_id => 1]);
        [$billedFirst, $coveredFirst] = $holdings;
        $this->assertInstanceOf(RecurringItem::class, $billedFirst);
        $this->assertInstanceOf(RecurringItem::class, $coveredFirst);
        $due = (string) $this->app->make(RecurringItemReader::class)->view($billedFirst)->details->nextDueOn();
        $this->assertSame($due, $this->app->make(RecurringItemReader::class)->view($coveredFirst)->details->nextDueOn());
        $this->travelTo(CarbonImmutable::parse($due)->setTime(12, 0));

        $this->assertSame([], $this->dueFor($scheduleFirst->public_id, $due), 'The schedule leaves out a holding whose holder has room.');
        $this->cover();
        $this->assertSame([], $this->dueFor($jobFirst->public_id, $due));
        $this->assertSame([], $this->dueFor($scheduleFirst->public_id, $due));

        $this->assertNotNull($this->periodsOf($billedFirst)[1]->item_included_unit_id ?? null, 'Covered from its due day under the row.');
        $this->assertNotNull($this->periodsOf($coveredFirst)[1]->item_included_unit_id ?? null, 'Each member\'s own membership has its own room.');
    }

    public function test_a_holding_moved_to_a_plan_without_the_row_is_not_covered_nor_billed_its_holder_is_told_once_and_it_expires_onto_the_list(): void
    {
        $plan = $this->fixture->plan();
        $smaller = $this->smallerPlan();
        $item = $this->including($plan, 2);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($membership, $smaller, true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertInstanceOf(MembershipPlanChange::class, $changes->change($membership, $smaller, PlanChangeTimeframe::TermEnd, (string) $preview->atTermEnd, null, ShownPlanChange::of($changes, $membership, $smaller, PlanChangeTimeframe::TermEnd), ActedBy::personOrSystem($this->people->person()), true, true));
        $this->paidAgain($membership, 50, 21);
        $this->forgetQueuedJobs();

        $this->onDay(21);
        $this->cover();
        $this->cover();

        $this->assertSame($this->dayOf(20), $this->paidThroughOf($holding), 'Not covered.');
        $this->assertSame([], $this->dueFor($member->public_id, $this->dayOf(21)), 'Not billed.');
        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($holding->public_id), 'Told once.');
        $notices = $this->app->make(RecurringItemNotices::class);
        $this->assertTrue($notices->send(RecurringItemNotices::NO_LONGER_INCLUDED, $holding->public_id));
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === RecurringItemNotices::NO_LONGER_INCLUDED));
        $this->assertCount(1, $told);
        $this->assertSame($member->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame([$plan->name, $this->dayOf(34)], [$told[0]['target']->parameters['includedWith'], $told[0]['target']->parameters['graceEndsOn']]);
        $this->assertSame(RecurringItemState::Grace, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($this->dayOf(21)));

        $this->onDay(35);
        $this->cover();
        $this->assertSame([], $this->dueFor($member->public_id, $this->dayOf(35)));
        $this->assertFalse($notices->send(RecurringItemNotices::NO_LONGER_INCLUDED, $holding->public_id), 'Expired, the reason no longer holds.');
        $this->assertSame(RecurringItemState::Expired, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($this->dayOf(35)));
        $this->assertNull($this->app->make(ExpiredItemsTaskList::class)->find($holding->publicId()), 'Not yet past its clear-by day.');
        $this->onDay(66);
        $this->assertNotNull($this->app->make(ExpiredItemsTaskList::class)->find($holding->publicId()), 'Past its clear-by day, it stands in the Expired items list.');
    }

    public function test_a_holder_on_the_plan_in_grace_is_told_nothing_and_is_covered_from_the_due_day_once_paid_again(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->forgetQueuedJobs();

        $this->onDay(23);
        $this->cover();
        $this->assertSame([], $this->queued($holding->public_id), 'In grace on the plan, nothing is sent.');
        $this->assertSame($this->dayOf(20), $this->paidThroughOf($holding));

        $this->paidAgain($membership, 50, 21);
        $this->cover();

        $this->assertSame([$this->dayOf(21), $this->dayOf(50)], [$this->periodsOf($holding)[1]->starts_on, $this->periodsOf($holding)[1]->ends_on], 'Paid again within the grace, covered from the due day.');
        $this->assertSame([], $this->queued($holding->public_id));
    }

    public function test_a_row_lowered_below_what_is_held_keeps_each_term_and_the_earliest_stay_covered(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 3);
        [$member, $membership] = $this->onPlan($plan);
        $taken = [$this->take($member, $item)->holding, $this->take($member, $item)->holding, $this->take($member, $item)->holding];
        $this->forgetQueuedJobs();

        $this->setIncluded($item, [$plan->public_id => 1]);
        foreach ($taken as $holding) {
            $this->assertInstanceOf(RecurringItem::class, $holding);
            $this->assertSame($this->dayOf(20), $this->paidThroughOf($holding), 'Each keeps the term it was given.');
        }
        $this->paidAgain($membership, 50, 21);
        $this->onDay(21);
        $this->cover();

        $this->assertSame([$this->dayOf(50), $this->dayOf(20), $this->dayOf(20)], array_map(fn (?RecurringItem $holding): ?string => $holding === null ? null : $this->paidThroughOf($holding), $taken), 'The earliest stays covered, and the rest are not.');
        $this->assertSame([[], [RecurringItemNotices::NO_LONGER_INCLUDED], [RecurringItemNotices::NO_LONGER_INCLUDED]], array_map(fn (?RecurringItem $holding): array => $holding === null ? [] : $this->queued($holding->public_id), $taken));
    }

    public function test_a_paid_unit_due_with_the_membership_s_renewal_waits_for_it_and_is_covered_once_it_is_paid_or_billed_once_its_grace_runs_out(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->items->item(yearly: 6000, monthly: 600);
        $this->items->unit($item);
        $this->items->unit($item);
        $term = $this->items->term($item, PlanTerm::Monthly);
        [$renewed, $paid] = $this->onPlan($plan);
        [$lapsed, $unpaid] = $this->onPlan($plan);
        $holdings = [];
        foreach ([$renewed, $lapsed] as $member) {
            $holdings[] = $this->holdings->taken($member, $term)->holding;
        }
        $this->work();
        [$coveredOnce, $billedOnce] = $holdings;
        $this->assertInstanceOf(RecurringItem::class, $coveredOnce);
        $this->assertInstanceOf(RecurringItem::class, $billedOnce);
        $due = (string) $this->app->make(RecurringItemReader::class)->view($coveredOnce)->details->nextDueOn();
        $dayBefore = CarbonImmutable::parse($due)->subDay()->format('Y-m-d');
        foreach ([$paid, $unpaid] as $membership) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->dayOf(21), $dayBefore, MembershipWriter::Payment));
        }
        $this->setIncluded($item, [$plan->public_id => 1]);
        $this->travelTo(CarbonImmutable::parse($due)->setTime(12, 0));

        $this->assertSame([], $this->dueFor($renewed->public_id, $due), 'On the shared due day the unit waits for the renewal, and is not billed with it.');
        $this->assertSame([], $this->dueFor($lapsed->public_id, $due));
        $this->cover();
        $this->assertCount(1, $this->periodsOf($coveredOnce), 'Not covered before the renewal is paid.');

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->recordPeriod($paid, $due, CarbonImmutable::parse($due)->addDays(29)->format('Y-m-d'), MembershipWriter::Payment));
        $this->cover();
        $this->assertNotNull($this->periodsOf($coveredOnce)[1]->item_included_unit_id ?? null, 'Covered under the row once the renewal is paid.');
        $this->assertSame([], $this->dueFor($renewed->public_id, $due));

        $graceEndsOn = (string) $this->app->make(RecurringItemReader::class)->view($billedOnce)->details->graceEndsOn();
        $this->travelTo(CarbonImmutable::parse($graceEndsOn)->setTime(12, 0));
        $this->assertSame([$billedOnce->public_id], $this->dueFor($lapsed->public_id, $graceEndsOn), 'The renewal never paid, it is billed as any unit is before it can expire.');
    }

    public function test_an_included_unit_keeps_its_place_through_its_grace_so_a_take_before_the_job_runs_is_charged(): void
    {
        $plan = $this->fixture->plan(4);
        $item = $this->including($plan, 1);
        $family = $this->family($plan);
        $included = $this->take($family['adult'], $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $included);
        $this->paidAgain($family['membership'], 50, 21);
        $this->onDay(21);

        $this->assertNotNull($this->take($family['payer'], $item)->charge, 'The renewal paid and the job not yet run, the included unit keeps its place.');
        $this->cover();

        $this->assertSame($this->dayOf(50), $this->paidThroughOf($included), 'And is covered again.');
    }

    public function test_a_lowered_row_keeps_the_units_included_earliest_whatever_their_due_days(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member, $membership] = $this->onPlan($plan);
        $this->paidAgain($membership, 90, 21);
        $earliest = $this->holdings->taken($member, $this->items->term($item, PlanTerm::Monthly))->holding;
        $later = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $earliest);
        $this->assertInstanceOf(RecurringItem::class, $later);
        $this->forgetQueuedJobs();
        $this->setIncluded($item, [$plan->public_id => 1]);
        $due = (string) $this->app->make(RecurringItemReader::class)->view($earliest)->details->nextDueOn();
        $this->assertLessThan($this->dayOf(90), $due, 'The one included earliest falls due first.');

        $this->travelTo(CarbonImmutable::parse($due)->setTime(12, 0));
        $this->cover();
        $this->assertCount(2, $this->periodsOf($earliest), 'Included earliest, it keeps its unit though the other still holds one that day.');

        $this->paidAgain($membership, 150, 91);
        $reader = $this->app->make(RecurringItemReader::class);
        for ($turn = 0; $turn < 4 && ($next = (string) $reader->view($earliest)->details->nextDueOn()) <= $this->dayOf(91); $turn++) {
            $this->travelTo(CarbonImmutable::parse($next)->setTime(12, 0));
            $this->cover();
        }
        $this->onDay(91);
        $this->cover();
        $this->assertSame($this->dayOf(90), $this->paidThroughOf($later), 'The one included later is not covered at its next due day.');
        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($later->public_id), 'And is told once.');
    }

    public function test_where_the_membership_s_grace_is_longer_than_the_item_s_the_notice_goes_out_before_the_unit_can_expire(): void
    {
        $plan = $this->fixture->plan(1, 30);
        $item = $this->including($plan, 2);
        [$member] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->forgetQueuedJobs();

        $this->onDay(21);
        $this->cover();
        $this->assertSame([], $this->queued($holding->public_id), 'Waiting for the renewal, nothing is sent.');
        $this->onDay(34);
        $this->cover();

        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($holding->public_id), 'Told on the last day of its grace at the latest.');
        $this->assertSame(RecurringItemState::Grace, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($this->dayOf(34)), 'Before it can expire.');
    }

    /**
     * What the billing schedule bills a payer on a day, by the holdings' public ids.
     *
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day.
     * @return list<string>
     */
    private function dueFor(string $payerId, string $day): array
    {
        return array_map(static fn (DueItem $due): string => $due->forId, $this->app->make(RecurringItemDues::class)->itemsDue($payerId, $day, MembershipBiller::Here));
    }

    /**
     * A plan for one person, monthly, cheaper than the fixture's, which a membership moves down to.
     */
    private function smallerPlan(): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan('Smaller plan '.$this->unknownId()->value, new Money(1000, 'USD'), PlanTerm::Monthly, 1, 14 * Plan::SECONDS_A_DAY, false, true));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }
}
