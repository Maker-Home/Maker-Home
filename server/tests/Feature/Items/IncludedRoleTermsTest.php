<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Memberships\Standing;
use App\Models\Certifications\Certification;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use App\Services\Certifications\Certifications;
use App\Services\Items\IncludedUnits;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Permissions\HoldingLimit;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Tests\Support\FakeActorContext;

/**
 * Units included with a role over their terms (docs/design.md SVC-11, PRM-5, CERT-2), with the clock
 * stopped: a holding under a role keeps its row and never takes a household's plan unit from the member
 * who holds that; a role held twice runs to the later end; a role's row lowered keeps each holder's units
 * included earliest; a row taken off keeps its holdings' terms and gives no room; a paid holding whose
 * holder gains the role is covered on its due day; a role's holder whose membership is in grace is covered
 * all the same. A certification an item includes units with is not deleted, and a row already on an item
 * whose role was retired since is kept when the item is saved.
 */
final class IncludedRoleTermsTest extends IncludedSourcesTestCase
{
    public function test_a_holding_under_a_role_stays_under_it_and_never_takes_the_household_s_plan_unit(): void
    {
        $plan = $this->fixture->plan(4);
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $family = $this->family($plan);
        $this->holds($family['adult'], $role);
        $underRole = $this->take($family['adult'], $item)->holding;
        $this->setRows($item, [new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, 1), new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $underPlan = $this->take($family['payer'], $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $underRole);
        $this->assertInstanceOf(RecurringItem::class, $underPlan);
        [$planRow, $roleRow] = [$this->rowOf($item, 'plan_id'), $this->rowOf($item, 'role_id')];
        $this->assertSame($planRow->id, $this->periodsOf($underPlan)[0]->item_included_unit_id);

        $this->assertSame($roleRow->id, $this->app->make(IncludedUnits::class)->roomFor($item, $family['adult'], $this->dayOf(0), $underRole)?->with->row->id, 'The adult\'s unit is asked about under its own row first.');
        $this->paidAgain($family['membership'], 800, 21);
        $this->forgetQueuedJobs();
        foreach ([$underPlan, $underRole] as $holding) {
            $this->onDueDay($holding);
            $this->cover();
        }

        $this->assertSame($roleRow->id, $this->periodsOf($underRole)[1]->item_included_unit_id ?? null, 'The role\'s unit stays under the role.');
        $this->assertSame($planRow->id, $this->periodsOf($underPlan)[1]->item_included_unit_id ?? null, 'The plan\'s unit stays the payer\'s.');
        $this->assertSame([], [...$this->queued($underRole->public_id), ...$this->queued($underPlan->public_id)], 'Nobody is told it is no longer included.');
    }

    public function test_a_holding_that_left_the_plan_for_a_role_comes_back_after_the_unit_its_household_took_since(): void
    {
        $plan = $this->fixture->plan(4);
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, 1), new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $family = $this->family($plan);
        $this->holds($family['adult'], $role, CarbonImmutable::parse($this->dayOf(30))->setTime(12, 0));
        $left = $this->take($family['adult'], $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $left);
        [$planRow, $roleRow] = [$this->rowOf($item, 'plan_id'), $this->rowOf($item, 'role_id')];
        $this->assertSame($planRow->id, $this->periodsOf($left)[0]->item_included_unit_id);
        $this->forgetQueuedJobs();

        $this->onDay(21);
        $this->cover();
        $this->assertSame($roleRow->id, $this->periodsOf($left)[1]->item_included_unit_id ?? null, 'Before the renewal is paid that day, the job moves it under the role.');
        $this->paidAgain($family['membership'], 50, 21);
        $this->onDay(22);
        $taken = $this->take($family['payer'], $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $taken);
        $this->assertSame($planRow->id, $this->periodsOf($taken)[0]->item_included_unit_id, 'The payer takes the plan\'s unit it left.');

        $this->onDay(30);
        $this->cover();
        $this->assertCount(2, $this->periodsOf($left), 'Once the role ends, it does not take back the plan\'s unit.');
        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($left->public_id));
        $this->paidAgain($family['membership'], 100, 51);
        $this->onDueDay($taken);
        $this->cover();

        $this->assertSame($planRow->id, $this->periodsOf($taken)[1]->item_included_unit_id ?? null, 'The payer keeps the plan\'s unit.');
        $this->assertNotContains(RecurringItemNotices::NO_LONGER_INCLUDED, $this->queued($taken->public_id), 'The payer is not told it is no longer included.');
    }

    public function test_a_role_held_everywhere_and_for_an_area_runs_to_the_later_end(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $steward = $this->member();
        $this->holds($steward, $role, CarbonImmutable::parse($this->dayOf(5))->setTime(12, 0));
        $this->holds($steward, $role, CarbonImmutable::parse($this->dayOf(12))->setTime(12, 0), new HoldingLimit(HoldingLimitType::Area, $this->area()->public_id));

        $holding = $this->take($steward, $item)->holding;

        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->assertSame($this->dayOf(11), $this->paidThroughOf($holding), 'To the day before the later of the two ends.');
        $this->assertInstanceOf(Charge::class, $this->take($steward, $item)->charge, 'Held twice, the role is still one row of one unit.');
    }

    public function test_a_role_s_row_lowered_keeps_each_holder_s_units_included_earliest_and_its_holder_in_grace_is_covered(): void
    {
        $this->onDay(0);
        $plan = $this->fixture->plan();
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 2)]);
        [$steward] = $this->onPlan($plan);
        [$other] = $this->onPlan($plan);
        $this->holds($steward, $role);
        $this->holds($other, $role);
        $first = $this->take($steward, $item)->holding;
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $second = $this->take($steward, $item)->holding;
        $others = $this->take($other, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $first);
        $this->assertInstanceOf(RecurringItem::class, $second);
        $this->assertInstanceOf(RecurringItem::class, $others);
        $this->setRows($item, [new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $due = $this->dueOn($first);
        $this->assertSame([$due, $due], [$this->dueOn($second), $this->dueOn($others)]);
        $lastPaid = CarbonImmutable::parse($this->dayOf(0))->diffInDays(CarbonImmutable::parse($due)) - 1;
        foreach ([$steward, $other] as $holder) {
            $this->paidAgain($this->app->make(MembershipStandings::class)->personOn($holder, $this->dayOf(0))->membership ?? throw new \LogicException('A member has a membership.'), (int) $lastPaid, 21);
        }
        $this->forgetQueuedJobs();

        $this->onDueDay($first);
        $this->assertSame(Standing::Grace, $this->app->make(MembershipStandings::class)->personOn($steward, $due)->standing, 'The holder\'s membership is in grace on the due day.');
        $this->cover();

        $this->assertSame([2, 1, 2], [count($this->periodsOf($first)), count($this->periodsOf($second)), count($this->periodsOf($others))], 'Each holder keeps the one included earliest, whatever the other holder holds, though their memberships are in grace.');
        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($second->public_id));
        $this->assertSame([], $this->dueFor($steward, $due), 'Neither is billed.');
    }

    public function test_a_role_s_row_taken_off_keeps_its_holdings_terms_gives_no_room_and_their_holders_are_told(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 2)]);
        $steward = $this->member();
        $this->holds($steward, $role);
        $holding = $this->take($steward, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $paidThrough = $this->paidThroughOf($holding);
        $this->setRows($item, []);
        [, $as] = $this->signedIn([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $this->assertFalse($this->rowOf($item, 'role_id')->offered, 'Kept, as no longer offered.');
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertStatus(200)->assertJsonPath('includedWith.role.id', $role->public_id)->assertJsonPath('paidThrough', $paidThrough);
        $this->assertInstanceOf(Charge::class, $this->take($steward, $item)->charge, 'It gives no room.');
        $this->forgetQueuedJobs();
        $this->onDueDay($holding);
        $this->cover();
        $this->cover();

        $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($holding->public_id), 'Its holder is told once on its due day.');
    }

    public function test_a_paid_holding_whose_holder_gains_the_role_is_covered_under_it_on_its_due_day(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $member = $this->member();
        $taken = $this->take($member, $item);
        $this->assertInstanceOf(Charge::class, $taken->charge, 'Without the role, it is charged.');
        $this->assertInstanceOf(RecurringItem::class, $taken->holding);
        $this->work();
        $this->holds($member, $role);
        $due = $this->dueOn($taken->holding);
        $this->onDueDay($taken->holding);

        $this->assertSame([], $this->dueFor($member, $due), 'The schedule leaves it to the role.');
        $this->cover();

        $this->assertSame($this->rowOf($item, 'role_id')->id, $this->periodsOf($taken->holding)[1]->item_included_unit_id ?? null, 'Covered from its due day under the role.');
    }

    public function test_a_certification_an_item_includes_units_with_is_not_deleted_and_a_row_whose_role_was_retired_is_kept_when_the_item_is_saved(): void
    {
        $certification = $this->certification(null, 0, 0);
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Certification, $certification->public_id, 1), new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 2)]);
        $certifications = $this->app->make(Certifications::class);

        $refused = $this->actors->actingAs(FakeActorContext::person(), static fn (): Certification|Refusal => $certifications->delete($certification));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::CertificationInUse, $refused->code);
        $this->assertSame('An item still includes units with this certification. Take it off the item\'s included units first.', $refused->message);

        $this->assertTrue($this->app->make(RoleService::class)->retire($role, ActedBy::system()));
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'role', 'roleId' => $role->public_id, 'units' => 2]]], $as)
            ->assertStatus(200)->assertJsonPath('includedUnits.0.role.id', $role->public_id)->assertJsonCount(1, 'includedUnits');
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'role', 'roleId' => $role->public_id, 'units' => 3]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertInstanceOf(Certification::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): Certification|Refusal => $certifications->delete($certification)), 'Once it is taken off the item, it is deleted.');
    }

    /**
     * A holding's next due day.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function dueOn(RecurringItem $holding): string
    {
        return (string) $this->app->make(RecurringItemReader::class)->view($holding)->facts->nextDueOn();
    }

    /**
     * Move the clock to noon of a holding's next due day.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function onDueDay(RecurringItem $holding): void
    {
        $this->travelTo(CarbonImmutable::parse($this->dueOn($holding))->setTime(12, 0));
    }

    /**
     * Set an item's included units whole, through the items part.
     *
     * @param  Item  $item  The item.
     * @param  list<IncludedUnitInput>  $rows  The rows.
     */
    private function setRows(Item $item, array $rows): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Items::class)->change($item, new ItemChange(includedUnits: $rows)));
    }

    /**
     * The newest row of an item that names a record in a column.
     *
     * @param  Item  $item  The item.
     * @param  string  $column  `plan_id`, `role_id` or `certification_id`.
     */
    private function rowOf(Item $item, string $column): ItemIncludedUnit
    {
        return $this->stored(ItemIncludedUnit::class)->where('item_id', $item->id)->whereNotNull($column)->orderByDesc('id')->firstOrFail();
    }
}
