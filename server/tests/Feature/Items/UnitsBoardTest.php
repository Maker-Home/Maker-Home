<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\UnitRelease;
use App\Services\Items\ItemUnits;
use App\Services\Items\ItemWaitlists;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The units board and what is left in a unit (docs/design.md SVC-14, SVC-15): each unit of an item stands in
 * one of six states, worked out when asked; a unit to be cleared carries its clear-by day; the item says how
 * many stand in each, to a caller who may list its units; a unit's holder is named only to a caller who may
 * read the holding, by a role or as the holder, the payer or an adult of the holder's household; an item takes
 * its days to clear; and a unit confirmed empty keeps the line its confirmer wrote.
 */
final class UnitsBoardTest extends RecurringItemsTestCase
{
    public function test_each_unit_stands_in_its_state_and_the_item_counts_them(): void
    {
        $item = $this->items->item();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $this->items->unit($item, 'P-1');
        $this->holdings->given($this->member(), $term, $this->people->person());
        $this->holdings->brought($this->people->person(), $term, $this->items->unit($item, 'P-2'), -5);
        $this->holdings->brought($this->people->person(), $term, $this->items->unit($item, 'P-3'), -20);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $this->app->make(ItemWaitlists::class)->join($item, $this->member())));
        $this->items->unit($item, 'P-4');
        $this->items->unit($item, 'P-5');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ItemUnits::class)->retire($this->items->unit($item, 'P-6')));
        [, $as] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersRecurringItemView]);
        [, $member] = $this->signedIn();

        $rows = collect([
            ...(array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units', headers: $as)->assertStatus(200)->json('items'),
            ...(array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?retired=true', headers: $as)->assertStatus(200)->json('items'),
        ]);

        $this->assertSame(['P-1', 'P-2', 'P-3', 'P-4', 'P-5', 'P-6'], $rows->pluck('number')->all(), 'The list gives the units not retired, and the retired ones alone where asked.');
        $this->assertSame(['paid', 'overdue', 'toClear', 'offered', 'free', 'outOfUse'], $rows->pluck('state')->all());
        $today = $this->app->make(MembershipDays::class)->today();
        $this->assertSame([null, null, MembershipDetails::addDays($today, -20 + 14 + 1 + 30), null, null, null], $rows->pluck('clearBy')->all(), 'To be cleared its days to clear after the first day it stood expired.');
        $this->assertSame([true, true, true, false, false, false], $rows->map(static fn (array $row): bool => $row['holder'] !== null)->all());
        $this->assertSame(['paid' => 1, 'overdue' => 1, 'toClear' => 1, 'offered' => 1, 'free' => 1, 'outOfUse' => 1], self::withoutTags($this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $as)->assertStatus(200)->json('unitsByState')));
        $this->assertArrayNotHasKey('unitsByState', (array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $member)->assertStatus(200)->json(), 'Left out for a caller who may not list its units.');
        $kept = collect((array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units?state=toClear,offered', headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame(['P-3', 'P-4'], $kept->pluck('number')->all());
    }

    public function test_a_unit_s_holder_is_named_only_to_a_caller_who_may_read_the_holding(): void
    {
        $family = $this->fixture->family();
        $item = $this->items->item();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $adultUnit = $this->items->unit($item, 'H-1');
        $this->holdings->given($family['adult'], $term, $this->people->person());
        $payerUnit = $this->items->unit($item, 'H-2');
        $this->holdings->given($family['payer'], $term, $this->people->person());
        $asked = [
            'a role that reads every holding' => [$this->signedIn([Permission::MembersItemUnitView, Permission::MembersRecurringItemView])[1], [$adultUnit->number, $payerUnit->number]],
            'the holder' => [$this->signedIn([Permission::MembersItemUnitView], person: $family['adult'])[1], [$adultUnit->number, $payerUnit->number]],
            'the payer' => [$this->signedIn([Permission::MembersItemUnitView], person: $family['payer'])[1], [$adultUnit->number, $payerUnit->number]],
            'nobody to the holding' => [$this->signedIn([Permission::MembersItemUnitView])[1], []],
        ];

        foreach ($asked as $who => [$headers, $named]) {
            $rows = (array) $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units', headers: $headers)->assertStatus(200)->json('items');
            $this->assertSame($named, array_values(array_map(static fn (array $row): string => $row['number'], array_filter($rows, static fn (array $row): bool => $row['holder'] !== null))), "Named to {$who}.");
        }
        $this->assertSame($family['adult']->public_id, $this->callOperation('GET', '/api/v1/itemUnits/'.$adultUnit->public_id, headers: $asked['the holder'][0])->assertStatus(200)->json('unit.holder.id'));
    }

    public function test_an_item_takes_its_days_to_clear_and_a_unit_confirmed_empty_keeps_the_line_written(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit, Permission::MembersItemUnitEdit, Permission::MembersItemUnitView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $body = ['name' => 'Bin '.$this->ids->next()->value, 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        $id = (string) $this->callOperation('POST', '/api/v1/items', $body, $admin)->assertStatus(201)->assertJsonPath('clearDays', 30)->json('id');
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$id, ['clearDays' => 7], $admin)->assertStatus(200)->assertJsonPath('clearDays', 7);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$id, ['clearDays' => 366], $admin)->assertStatus(400);
        $item = $this->stored(Item::class)->where('public_id', $id)->sole();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $noted = $this->items->unit($item, 'N-1');
        $noting = $this->holdings->brought($this->people->person(), $term, $noted, -10);
        $plain = $this->items->unit($item, 'N-2');
        $this->holdings->brought($this->people->person(), $term, $plain, -10);
        $this->assertSame(MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), -10 + 1 + 7), $this->callOperation('GET', '/api/v1/itemUnits/'.$noted->public_id, headers: $admin)->json('unit.clearBy'));

        $this->callOperationFromRead('POST', '/api/v1/itemUnits/'.$noted->public_id.'/confirmEmpty', ['note' => 'Two jars of screws, kept on the shelf.'], $admin)->assertStatus(200)->assertJsonPath('unit.state', 'free');
        $this->callOperationFromRead('POST', '/api/v1/itemUnits/'.$plain->public_id.'/confirmEmpty', null, $admin)->assertStatus(200);

        $release = $this->stored(UnitRelease::class)->where('item_unit_id', $noted->id)->sole();
        $this->assertSame('Two jars of screws, kept on the shelf.', $release->note);
        $this->assertNull($this->stored(UnitRelease::class)->where('item_unit_id', $plain->id)->sole()->note);
        $entry = DB::table('audit_entries')->where('record_type', 'unitRelease')->where('record_public_id', $release->public_id)->sole();
        $this->assertStringContainsString('Two jars of screws', (string) $entry->changes);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$noting->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('unitReleaseNote', 'Two jars of screws, kept on the shelf.');
    }
}
