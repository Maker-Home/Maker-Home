<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use App\Models\Permissions\Role;
use App\Services\Audit\MigrationWindow;
use App\Services\Items\IncludedUnitsTable;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An item's included units through the API (docs/design.md SVC-11, MEM-3): createItem and changeItem take
 * them whole, a row whose plan is sent again keeping its id, through the audit trail; a row taken off
 * that a holding's term names is kept as no longer offered, gives no room, and its plan sent again makes a
 * new row; they are refused on
 * an item with no numbered units, with a plan twice, a row of the type role that names a plan, units
 * under one and a plan that does not exist; an item is answered with them only to a caller who may manage
 * items; the list of recurring items keeps to whether each is included. While the migration that adds them
 * is pending, a take is charged and a holding billed as before, and setting them is refused as
 * unavailable; while the one that adds a role and a certification to a row is, a plan's row works as
 * before and a role's is refused as unavailable.
 */
final class ItemIncludedUnitsTest extends IncludedUnitsTestCase
{
    public function test_an_item_is_made_and_changed_with_its_included_units_whole_through_the_audit_trail(): void
    {
        $plan = $this->fixture->plan();
        $other = $this->fixture->plan(4);
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $made = $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'includedUnits' => [['type' => 'plan', 'planId' => $plan->public_id, 'units' => 2]]], $as)
            ->assertStatus(201)->assertJsonPath('includedUnits.0.type', 'plan')->assertJsonPath('includedUnits.0.plan.id', $plan->public_id)
            ->assertJsonPath('includedUnits.0.plan.name', $plan->name)->assertJsonPath('includedUnits.0.units', 2);
        $rowId = (string) $made->json('includedUnits.0.id');
        $itemId = (string) $made->json('id');

        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$itemId, ['includedUnits' => [['type' => 'plan', 'planId' => $other->public_id, 'units' => 2], ['type' => 'plan', 'planId' => $plan->public_id, 'units' => 1]]], $as)
            ->assertStatus(200)->assertJsonPath('includedUnits.0.id', $rowId)->assertJsonPath('includedUnits.0.units', 1)->assertJsonPath('includedUnits.1.plan.id', $other->public_id);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$itemId, ['includedUnits' => [['type' => 'plan', 'planId' => $other->public_id, 'units' => 2]]], $as)
            ->assertStatus(200)->assertJsonCount(1, 'includedUnits');

        $this->assertNull($this->stored(ItemIncludedUnit::class)->where('public_id', $rowId)->first(), 'A row left out is removed.');
        $this->assertSame(['created', 'updated', 'deleted'], DB::table('audit_entries')->where('record_type', 'itemIncludedUnit')->where('record_public_id', $rowId)->orderBy('sequence')->pluck('action')->all());
        $this->callOperation('GET', '/api/v1/items/'.$itemId, headers: $as)->assertStatus(200)->assertJsonCount(1, 'includedUnits');
        $this->assertArrayNotHasKey('includedUnits', (array) $this->callOperation('GET', '/api/v1/items/'.$itemId)->assertStatus(200)->json(), 'Left out for a caller who may not manage items.');
    }

    public function test_a_row_taken_off_that_a_term_names_is_kept_not_offered_gives_no_room_and_its_plan_added_again_is_a_new_row(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $row = $this->stored(ItemIncludedUnit::class)->where('item_id', $item->id)->sole();
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => []], $as)->assertStatus(200)->assertJsonPath('includedUnits', []);

        $kept = $this->stored(ItemIncludedUnit::class)->whereKey($row->id)->sole();
        $this->assertFalse($kept->offered, 'Kept, as no longer offered.');
        $this->assertSame($row->id, $this->periodsOf($holding)[0]->item_included_unit_id, 'The term still names it.');
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertStatus(200)->assertJsonPath('includedWith.plan.id', $plan->public_id);
        $this->assertNotNull($this->take($member, $item)->charge, 'It gives no room from then on.');

        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'plan', 'planId' => $plan->public_id, 'units' => 2]]], $as)->assertStatus(200)->assertJsonCount(1, 'includedUnits');
        $again = $this->stored(ItemIncludedUnit::class)->where('item_id', $item->id)->where('offered', true)->sole();
        $this->assertNotSame($row->id, $again->id, 'The plan added again is a new row.');
        $this->assertNull($this->take($member, $item)->charge, 'Which gives room again.');
    }

    public function test_included_units_are_refused_where_they_cannot_stand(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $row = ['type' => 'plan', 'planId' => $plan->public_id, 'units' => 1];
        $before = $this->stored(Item::class)->count();

        $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'numbered' => false, 'includedUnits' => [$row]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.includedUnits', 'Only for an item with numbered units.');
        $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'includedUnits' => [$row, $row]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'includedUnits' => [[...$row, 'type' => 'role']]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'includedUnits' => [[...$row, 'units' => 0]]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $refused = $this->callOperation('POST', '/api/v1/items', [...$this->body(), 'includedUnits' => [[...$row, 'planId' => $this->unknownId()->value]]], $as);
        $refused->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['includedUnits.0.planId' => 'No plan has this id.']);

        $this->assertSame($before, $this->stored(Item::class)->count(), 'Nothing is made where it refuses.');
    }

    public function test_the_list_of_recurring_items_keeps_to_whether_each_is_included(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        $included = $this->take($member, $item)->holding;
        $charged = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $included);
        $this->assertInstanceOf(RecurringItem::class, $charged);
        [, $as] = $this->signedIn([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $ids = static fn (array $page): array => array_map(static fn (array $row): string => (string) $row['id'], (array) $page['items']);
        $yes = $ids((array) $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$item->public_id.'&included=true', headers: $as)->assertStatus(200)->json());
        $no = $ids((array) $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$item->public_id.'&included=false', headers: $as)->assertStatus(200)->json());

        $this->assertSame([[$included->public_id], [$charged->public_id]], [$yes, $no]);
    }

    public function test_while_the_migration_is_pending_a_take_is_charged_and_a_holding_billed_as_before_and_setting_them_is_unavailable(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member] = $this->onPlan($plan);
        $held = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $held);
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE recurring_item_periods DROP COLUMN membership_id');
                DB::statement('ALTER TABLE recurring_item_periods DROP COLUMN item_included_unit_id');
                DB::statement('DROP TABLE item_included_units');
            });
            $this->tableAsked();

            $taken = $this->take($member, $item);
            $this->assertInstanceOf(Charge::class, $taken->charge, 'Charged as before.');
            $this->assertNull($this->app->make(RecurringItemReader::class)->view($held)->facts->includedUnitKey);
            $this->assertContains($member->public_id, $this->app->make(RecurringItemDues::class)->payersDue($this->dayOf(21), MembershipBiller::Here), 'Billed as before.');
            $this->cover();
            $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'plan', 'planId' => $plan->public_id, 'units' => 1]]], $as)
                ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $as)->assertStatus(200)->assertJsonPath('includedUnits', []);
            $this->assertFalse(Schema::hasTable('item_included_units'));
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    public function test_while_the_migration_of_roles_and_certifications_is_pending_a_plan_s_row_works_and_a_role_s_is_unavailable(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        $roleId = $this->stored(Role::class)->orderBy('id')->firstOrFail()->public_id;
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE item_included_units DROP COLUMN certification_id');
                DB::statement('ALTER TABLE item_included_units DROP COLUMN role_id');
            });
            $this->tableAsked();

            $this->assertNull($this->take($member, $item)->charge, 'A plan\'s row includes as before.');
            $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'role', 'roleId' => $roleId, 'units' => 1]]], $as)
                ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['includedUnits' => [['type' => 'plan', 'planId' => $plan->public_id, 'units' => 2]]], $as)
                ->assertStatus(200)->assertJsonPath('includedUnits.0.type', 'plan')->assertJsonPath('includedUnits.0.units', 2);
            $this->assertFalse(Schema::hasColumn('item_included_units', 'role_id'));
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * Ask anew whether the included units are there: a new guard, and the shared services that hold one,
     * or hold a reader that does, made again.
     */
    private function tableAsked(): void
    {
        $this->app->instance(IncludedUnitsTable::class, new IncludedUnitsTable($this->app->make(ConnectionResolverInterface::class)));
        $this->forgetHoldings();
        foreach ([RecurringItems::class, RecurringItemReader::class, RecurringItemDues::class, Charger::class, ChargeWorker::class] as $shared) {
            $this->app->forgetInstance($shared);
        }
        $this->holdings = $this->app->make(RecurringItemFixture::class);
    }

    /**
     * The body of making an item with numbered units.
     *
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return [
            'name' => 'Storage bin '.$this->unknownId()->value,
            'prices' => [['term' => 'yearly', 'price' => 6000]],
            'numbered' => true,
            'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 1209600,
        ];
    }
}
