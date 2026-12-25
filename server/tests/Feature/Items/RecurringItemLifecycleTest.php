<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * A holding of an extra item from its take to its unit found empty: ended by its member, in grace, expired, its unit
 * held until an admin confirms it empty (SVC-4, SVC-8, SVC-12).
 */
final class RecurringItemLifecycleTest extends RecurringItemsTestCase
{
    use CountsStatements;

    public function test_a_page_of_four_holdings_of_four_people_costs_the_statements_of_one(): void
    {
        $item = $this->items->item();
        $term = $this->yearly($item);
        $hold = function () use ($item, $term): void {
            $this->items->unit($item);
            $this->holdings->given($this->member(), $term, $this->people->person());
        };
        $hold();
        [, $admin] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$item->public_id.'&limit='.$limit, headers: $admin)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));
        foreach (range(2, 4) as $number) {
            $hold();
        }

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'holder'), 'id')), 'Four holdings, each of a person of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_an_ended_holding_keeps_its_unit_until_it_is_confirmed_empty(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $holding = $this->holdings->given($member, $this->yearly($item), $this->people->person());
        [, $admin] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit, Permission::MembersItemUnitView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $releases = '/api/v1/itemUnits/'.$unit->public_id.'/confirmEmpty';

        $ended = $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', null, $as)->assertStatus(200)->assertJsonPath('state', 'active')->assertJsonPath('nextDueOn', null);
        $this->assertNotNull($ended->json('endingAskedAt'));
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', null, $as)->assertStatus(200)->assertJsonPath('endingAskedAt', $ended->json('endingAskedAt'));
        $this->callOperationFromRead('POST', $releases, null, $admin)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemStillRuns');

        $this->travelTo(now()->addYears(2));
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit, Permission::MembersItemUnitView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'ended');
        $this->callOperation('GET', '/api/v1/itemUnits/'.$unit->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('unit.state', 'toClear')->assertJsonPath('holding.id', $holding->public_id);
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'An ended holding keeps its unit until it is found empty.');

        $this->callOperationFromRead('POST', $releases, null, $admin)->assertStatus(200)->assertJsonPath('holding', null)->assertJsonPath('unit.state', 'free');

        $release = $this->stored(UnitRelease::class)->where('recurring_item_id', $holding->id)->sole();
        $this->assertSame($unit->id, $release->item_unit_id);
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.ended', $holding->public_id));
        $this->assertSame(1, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'));
        $this->callOperationFromRead('POST', $releases, null, $admin)->assertStatus(409)->assertJsonPath('error.code', 'unitNotHeld');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', $releases, null, $admin)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
    }

    public function test_a_holding_is_in_grace_and_then_expired_with_its_unit_still_held(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item();
        $this->items->unit($item);
        $holding = $this->holdings->given($member, $this->yearly($item), $this->people->person());
        $paidThrough = (string) $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->json('paidThrough');

        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(3)->setTime(12, 0));
        [, $as] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertJsonPath('state', 'grace');
        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(20)->setTime(12, 0));
        [, $as] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertJsonPath('state', 'expired');
        [, $admin] = $this->signedIn([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $expired = collect((array) $this->callOperation('GET', '/api/v1/recurringItems?state=expired&itemId='.$item->public_id, headers: $admin)->assertStatus(200)->json('items'));
        $this->assertSame([$holding->public_id], $expired->pluck('id')->all());
        $this->assertSame([], $this->callOperation('GET', '/api/v1/recurringItems?state=active&itemId='.$item->public_id, headers: $admin)->json('items'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$this->unknownId()->value, headers: $admin)->assertStatus(200)->json('items'), 'A filter by an item of none keeps nothing.');
        $this->callOperation('GET', '/api/v1/recurringItems?held=true', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);
    }

    public function test_a_unit_names_its_holder_and_its_holding_only_to_a_caller_who_may_read_the_holding(): void
    {
        $member = $this->member();
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $this->holdings->given($member, $this->yearly($item), $this->people->person());
        [, $viewer] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $accountsOnly] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersItemUnitView]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MembersItemUnitView->value]], $admin)
            ->assertStatus(201)->json('key');

        $this->callOperation('GET', '/api/v1/itemUnits/'.$unit->public_id, headers: $viewer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('holding.holder.id', $member->public_id)->assertJsonPath('holding.holder.name', $member->display_name)->assertJsonPath('unit.state', 'paid');
        $this->callOperation('GET', '/api/v1/itemUnits/'.$unit->public_id, headers: ['MH-Integration-Key' => (string) $key])->assertStatus(200)
            ->assertJsonPath('holding', null)->assertJsonPath('unit.state', 'paid')->assertJsonPath('unit.holder', null);
        $this->callOperation('GET', '/api/v1/itemUnits/'.$this->unknownId()->value, headers: $viewer)->assertStatus(404);
    }

    public function test_another_person_s_holdings_are_refused_and_a_member_reads_their_own_with_a_personal_token(): void
    {
        $member = $this->member();
        $item = $this->items->item(numbered: false);
        $holding = $this->holdings->given($member, $this->yearly($item), $this->people->person());
        [, $other] = $this->signedIn();
        [, $personal] = $this->signedInWithPersonalToken(person: $member);
        $entries = $this->auditEntries();

        $refused = $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $other)->assertStatus(403);
        $this->assertSame($refused->getContent(), $this->callOperation('GET', '/api/v1/recurringItems/'.$this->unknownId()->value, headers: $other)->assertStatus(403)->getContent());
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/recurringItems', headers: $other)->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', null, $other)->assertStatus(403);
        $this->assertNull($this->stored(RecurringItem::class)->whereKey($holding->id)->value('ending_asked_at'));

        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $personal)->assertStatus(200)->assertJsonPath('holder.id', $member->public_id);
        $list = $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/recurringItems', headers: $personal)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$holding->public_id], collect((array) $list->json('items'))->pluck('id')->all());
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $list->json()));
        $this->assertSame($entries, $this->auditEntries(), 'Reading stores nothing.');
        $this->assertSame(0, DB::table('unit_releases')->where('recurring_item_id', $holding->id)->count());
    }
}
