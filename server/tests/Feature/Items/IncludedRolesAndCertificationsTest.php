<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Items\IncludedUnitType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use App\Models\Permissions\Role;
use App\Services\Items\RecurringItemNotices;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemTaken;
use App\Support\Permissions\HoldingLimit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Units of an item included with a role or a certification (docs/design.md SVC-11, PRM-4, PRM-5, CERT-6),
 * with the clock stopped: a role held everywhere or for one area includes them, and one ended or retired
 * gives no room; a certification current or due for renewal includes them, and one revoked, expired or
 * lapsed gives no room; a term runs no later than the day before the role's holding ends, or the
 * certification's last valid day; on the due day after either stops, the holding is not covered nor
 * billed and its holder is told once; a plan's, a role's and a certification's rows add up, and a role's
 * number is each holder's own. The rows are set through createItem and changeItem, answered with their
 * records, refused where they cannot stand, and named by a holding's includedWith.
 */
final class IncludedRolesAndCertificationsTest extends IncludedSourcesTestCase
{
    public function test_a_role_held_everywhere_or_for_one_area_includes_units_and_one_ended_or_retired_gives_no_room(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $everywhere = $this->member();
        $forAnArea = $this->member();
        $ended = $this->member();
        $retiredHolder = $this->member();
        $this->holds($everywhere, $role);
        $this->holds($forAnArea, $role, limit: new HoldingLimit(HoldingLimitType::Area, $this->area()->public_id));
        $this->holds($ended, $role, CarbonImmutable::now()->addHour());
        $retired = $this->role();
        $retiredItem = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $retired->public_id, 1)]);
        $this->holds($retiredHolder, $retired);
        // Retired in place, past the check that its holdings end first, so the retirement alone stands in the way.
        DB::transaction(static function () use ($retired): void {
            $retired->retired_at = CarbonImmutable::now();
            $retired->save();
        });

        $this->assertNull($this->take($everywhere, $item)->charge, 'Held everywhere, it is included.');
        $this->assertNull($this->take($forAnArea, $item)->charge, 'Held for one area, it is included.');
        $this->travelTo(CarbonImmutable::now()->addHours(2));
        $this->assertInstanceOf(Charge::class, $this->take($ended, $item)->charge, 'A holding that has ended gives no room.');
        $this->assertInstanceOf(Charge::class, $this->take($retiredHolder, $retiredItem)->charge, 'A retired role gives no room.');
    }

    public function test_a_certification_current_or_due_for_renewal_includes_units_and_one_revoked_expired_or_lapsed_gives_no_room(): void
    {
        $certification = $this->certification(10, 4, 3);
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Certification, $certification->public_id, 1)]);
        $current = $this->member();
        $due = $this->member();
        $revoked = $this->member();
        $expired = $this->member();
        $lapsed = $this->member();
        $this->certified($current, $certification, $this->dayOf(0));
        $this->certified($due, $certification, $this->dayOf(-7));
        $this->certified($revoked, $certification, $this->dayOf(0), revoked: true);
        $this->certified($expired, $certification, $this->dayOf(-11));
        $this->certified($lapsed, $certification, $this->dayOf(-14));

        $this->assertNull($this->take($current, $item)->charge, 'Current, it is included.');
        $this->assertNull($this->take($due, $item)->charge, 'Due for renewal, it is still included.');
        foreach (['revoked' => $revoked, 'expired' => $expired, 'lapsed' => $lapsed] as $state => $holder) {
            $this->assertInstanceOf(Charge::class, $this->take($holder, $item)->charge, "A holding {$state} gives no room.");
        }
    }

    public function test_a_term_ends_no_later_than_the_day_before_the_role_s_holding_ends_or_the_certification_s_last_valid_day(): void
    {
        $role = $this->role();
        $certification = $this->certification(6, 2, 2);
        $item = $this->numberedItem([
            new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Certification, $certification->public_id, 1),
        ]);
        $steward = $this->member();
        $instructor = $this->member();
        $this->holds($steward, $role, CarbonImmutable::parse($this->dayOf(10))->setTime(12, 0));
        $this->certified($instructor, $certification, $this->dayOf(0));

        $underRole = $this->take($steward, $item)->holding;
        $underCertification = $this->take($instructor, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $underRole);
        $this->assertInstanceOf(RecurringItem::class, $underCertification);

        $this->assertSame($this->dayOf(9), $this->paidThroughOf($underRole), 'To the day before the role\'s holding ends.');
        $this->assertSame($this->dayOf(5), $this->paidThroughOf($underCertification), 'To the certification\'s last valid day.');
        $this->assertNull($this->periodsOf($underRole)[0]->membership_id, 'A role\'s number is the holder\'s own, under no membership.');
    }

    public function test_on_the_due_day_after_a_role_ends_or_a_certification_stops_counting_the_holding_is_not_covered_nor_billed_and_its_holder_is_told_once(): void
    {
        $role = $this->role();
        $certification = $this->certification(6, 2, 2);
        $item = $this->numberedItem([
            new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Certification, $certification->public_id, 1),
        ]);
        $steward = $this->member();
        $instructor = $this->member();
        $this->holds($steward, $role, CarbonImmutable::parse($this->dayOf(10))->setTime(12, 0));
        $this->certified($instructor, $certification, $this->dayOf(0));
        $underRole = $this->take($steward, $item)->holding;
        $underCertification = $this->take($instructor, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $underRole);
        $this->assertInstanceOf(RecurringItem::class, $underCertification);
        $this->forgetQueuedJobs();

        foreach ([[6, $instructor, $underCertification, $certification->name], [10, $steward, $underRole, $role->name]] as [$day, $holder, $holding, $name]) {
            $this->onDay($day);
            $this->cover();
            $this->cover();

            $this->assertCount(1, $this->periodsOf($holding), 'Not covered.');
            $this->assertSame([], $this->dueFor($holder, $this->dayOf($day)), 'Not billed.');
            $this->assertSame([RecurringItemNotices::NO_LONGER_INCLUDED], $this->queued($holding->public_id), 'Told once.');
            $this->assertTrue($this->app->make(RecurringItemNotices::class)->send(RecurringItemNotices::NO_LONGER_INCLUDED, $holding->public_id));
            $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === RecurringItemNotices::NO_LONGER_INCLUDED && $sent['target']->recipient->person?->id === $holder->id));
            $this->assertCount(1, $told);
            $this->assertSame($name, $told[0]['target']->parameters['includedWith'], 'The notice names what it was included with.');
        }
    }

    public function test_a_plan_s_and_a_role_s_rows_add_up_each_counted_on_its_own_and_two_holders_of_a_role_each_have_their_own_number(): void
    {
        $plan = $this->fixture->plan();
        $role = $this->role();
        $item = $this->numberedItem([
            new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1),
        ]);
        [$member] = $this->onPlan($plan);
        $other = $this->member();
        $this->holds($member, $role);
        $this->holds($other, $role);
        $rows = $this->stored(ItemIncludedUnit::class)->where('item_id', $item->id)->orderBy('id')->get()->all();

        $first = $this->take($member, $item);
        $second = $this->take($member, $item);
        $third = $this->take($member, $item);
        $others = $this->take($other, $item);
        $othersSecond = $this->take($other, $item);

        $this->assertSame([true, true, false, true, false], array_map(static fn (ItemTaken $taken): bool => $taken->charge === null, [$first, $second, $third, $others, $othersSecond]));
        $this->assertInstanceOf(RecurringItem::class, $first->holding);
        $this->assertInstanceOf(RecurringItem::class, $second->holding);
        $this->assertSame([$rows[0]->id, $rows[1]->id], [$this->periodsOf($first->holding)[0]->item_included_unit_id, $this->periodsOf($second->holding)[0]->item_included_unit_id], 'The plan\'s row first, then the role\'s.');
    }

    public function test_the_rows_are_set_answered_and_named_through_the_api_and_refused_where_they_cannot_stand(): void
    {
        $role = $this->role();
        $certification = $this->certification(null, 0, 0);
        $item = $this->numberedItem([]);
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $path = '/api/v1/items/'.$item->public_id;

        $this->callOperationFromRead('PATCH', $path, ['includedUnits' => [['type' => 'role', 'roleId' => $role->public_id, 'units' => 2], ['type' => 'certification', 'certificationId' => $certification->public_id, 'units' => 1]]], $as)
            ->assertStatus(200)
            ->assertJsonPath('includedUnits.0.type', 'role')->assertJsonPath('includedUnits.0.role', ['id' => $role->public_id, 'name' => $role->name])->assertJsonPath('includedUnits.0.units', 2)
            ->assertJsonPath('includedUnits.1.type', 'certification')->assertJsonPath('includedUnits.1.certification', ['id' => $certification->public_id, 'name' => $certification->name]);
        $holder = $this->member();
        $this->certified($holder, $certification, $this->dayOf(0));
        $holding = $this->take($holder, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('includedWith.type', 'certification')->assertJsonPath('includedWith.certification.id', $certification->public_id);

        $retired = $this->role();
        $this->assertTrue($this->app->make(RoleService::class)->retire($retired, ActedBy::system()));
        $this->callOperationFromRead('PATCH', $path, ['includedUnits' => [['type' => 'role', 'roleId' => $retired->public_id, 'units' => 1]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['includedUnits.0.roleId' => 'No role has this id.']);
        $this->callOperationFromRead('PATCH', $path, ['includedUnits' => [['type' => 'certification', 'certificationId' => $this->unknownId()->value, 'units' => 1]]], $as)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['includedUnits.0.certificationId' => 'No certification has this id.']);
        $this->callOperationFromRead('PATCH', $path, ['includedUnits' => [['type' => 'role', 'certificationId' => $certification->public_id, 'units' => 1]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PATCH', $path, ['includedUnits' => [['type' => 'role', 'roleId' => $role->public_id, 'units' => 1], ['type' => 'role', 'roleId' => $role->public_id, 'units' => 2]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(2, 'includedUnits');
    }
}
