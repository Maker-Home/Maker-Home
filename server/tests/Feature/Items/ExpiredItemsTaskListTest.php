<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Memberships\MembershipDetails;
use App\Support\Permissions\StartingRoles;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\Tasks\TasksTestCase;

/**
 * The task list of expired items (docs/design.md QUE-3, SVC-6, SVC-8, SVC-15): a holding with a unit past its
 * clear-by day, expired or ended as its member asked, is an item about its holder, with its unit, where it is
 * and that day, while its unit has not been confirmed empty; none is an item before that day; it leaves when
 * the unit is confirmed empty or the holding is paid for again; a holding in grace, one with no unit and one
 * whose unit was confirmed empty are never items; the task list starts with the membership role; and an item is
 * given only to a caller who may see its holder's name and account (R106).
 */
final class ExpiredItemsTaskListTest extends TasksTestCase
{
    public function test_a_holding_whose_unit_is_past_its_clear_by_day_is_an_item_with_its_unit_until_the_unit_is_confirmed_empty(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $holdings = $this->app->make(RecurringItemFixture::class);
        $item = $items->item();
        $term = $items->term($item, PlanTerm::Yearly);
        $expiredUnit = $items->unit($item);
        // Paid through 60 days ago, its grace of 14 days past, and its 30 days to clear past too.
        $expired = $holdings->brought($this->people->person(), $term, $expiredUnit, -60);
        $ended = $holdings->brought($this->people->person(), $term, $items->unit($item), -40);
        // Ending asked 35 days ago, in grace: it stands ended from that day.
        $this->travelTo(now()->subDays(35));
        DB::transaction(fn (): RecurringItem => $this->app->make(RecurringItems::class)->end($ended));
        $this->travelBack();
        $notYet = $holdings->brought($this->people->person(), $term, $items->unit($item), -20);
        $inGrace = $holdings->brought($this->people->person(), $term, $items->unit($item), -5);
        $plain = $items->item(numbered: false);
        $noUnit = $holdings->brought($this->people->person(), $items->term($plain, PlanTerm::Yearly), null, -60);
        $taskList = $this->taskList();

        $queued = [];
        foreach ($taskList->reader()->list() as $entry) {
            $queued[$entry->recordId->value] = $entry;
        }

        $this->assertArrayHasKey($expired->public_id, $queued);
        $this->assertArrayHasKey($ended->public_id, $queued, 'One ended as asked keeps its unit until it is found empty.');
        $this->assertArrayNotHasKey($notYet->public_id, $queued, 'One expired but not yet past its clear-by day is no item yet.');
        $this->assertArrayNotHasKey($inGrace->public_id, $queued);
        $this->assertArrayNotHasKey($noUnit->public_id, $queued);
        $this->assertSame('recurringItem', $queued[$expired->public_id]->type->value);
        $this->assertSame($expired->holder_person_id, $queued[$expired->public_id]->person?->id);
        $today = $this->app->make(MembershipDays::class)->today();
        $clearBy = MembershipDetails::addDays($today, -60 + 14 + 1 + 30);
        $this->assertSame([$expiredUnit->number, $expiredUnit->location, $clearBy], [$queued[$expired->public_id]->unitToClear?->unitNumber, $queued[$expired->public_id]->unitToClear?->location, $queued[$expired->public_id]->unitToClear?->clearBy]);
        $this->assertSame(MembershipDetails::addDays($clearBy, 1), $this->app->make(MembershipDays::class)->dayOf($queued[$expired->public_id]->since), 'It is in the list since the day after its clear-by day.');
        $this->assertSame(MembershipDetails::addDays($today, -35 + 30), $queued[$ended->public_id]->unitToClear?->clearBy, 'One ended as asked in grace is to be cleared by its days to clear after the day it was asked.');
        $this->assertSame(count($queued), $taskList->reader()->count());
        $this->assertNotNull($taskList->reader()->find($expired->publicId()));
        $this->assertNull($taskList->reader()->find($inGrace->publicId()));

        DB::transaction(fn (): object => $this->app->make(RecurringItems::class)->confirmEmpty($expiredUnit, ActedBy::system()));

        $this->assertNull($taskList->reader()->find($expired->publicId()), 'Found empty, it leaves the list.');
        $this->assertNotNull($taskList->reader()->find($ended->publicId()));
    }

    public function test_a_holding_paid_for_again_leaves_the_task_list(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item();
        $holding = $this->app->make(RecurringItemFixture::class)->brought($this->people->person(), $items->term($item, PlanTerm::Yearly), $items->unit($item), -60);
        $taskList = $this->taskList();
        $this->assertNotNull($taskList->reader()->find($holding->publicId()));

        $today = $this->app->make(MembershipDays::class)->today();
        DB::transaction(static fn (): bool => (new RecurringItemPeriod(['recurring_item_id' => $holding->id, 'starts_on' => MembershipDetails::addDays($today, -59), 'ends_on' => MembershipDetails::addDays($today, 300), 'invoice_line_id' => null]))->save());

        $this->assertNull($taskList->reader()->find($holding->publicId()));
    }

    public function test_the_task_list_starts_with_the_membership_role_and_gives_an_item_only_to_who_may_see_its_holder(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item();
        $holding = $this->app->make(RecurringItemFixture::class)->brought($this->people->person(), $items->term($item, PlanTerm::Yearly), $items->unit($item), -60);
        $manager = $this->manager();
        $worker = $this->worker();
        $noMembers = $this->signedIn();
        $this->giveTaskList(TaskListKey::ExpiredItems, [$worker['role'], $noMembers['role']], $manager['headers']);

        $taskList = $this->taskList();
        $this->assertSame(['Expired services', ['Membership']], [$taskList->name, $taskList->startingRoles]);
        $this->assertSame(['membership'], array_map(static fn (string $name): ?string => StartingRoles::keyOf($name), $taskList->startingRoles));
        $seen = $this->itemsOf(TaskListKey::ExpiredItems, $worker['headers']);
        $this->assertSame($holding->public_id, $seen[$holding->public_id]['record']['id'] ?? null);
        $this->assertSame(['type' => 'recurringItem', 'id' => $holding->public_id], ApiTestCase::withoutTags($seen[$holding->public_id]['record']));
        $this->assertSame(['unitNumber', 'location', 'clearBy'], array_keys($seen[$holding->public_id]['unitToClear'] ?? []), 'The item says its unit, where it is and its clear-by day.');
        $this->assertSame([], $this->itemsOf(TaskListKey::ExpiredItems, $noMembers['headers']), 'Who may not see the holder is given no item about them.');
    }

    /**
     * The task list of expired items, as declared.
     */
    private function taskList(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::ExpiredItems);
        $this->assertNotNull($taskList);

        return $taskList;
    }
}
