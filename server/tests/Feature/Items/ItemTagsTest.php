<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ChangeItemRequest;
use App\Http\Requests\Items\ChangeItemUnitRequest;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Items\ItemWaitlists;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of items, their units and their holdings take the record's tag (docs/design.md API-26, SVC-1,
 * SVC-4, SVC-12), the clock stopped: changing an item, changing a unit and retiring it, ending a holding,
 * finding its unit empty and renewing it are each refused from a tag another's change moved past, with nothing
 * written and no audit entry, and taken from the current one, answering the record with its new tag where it
 * answers one. What is worked out at each read from other records leaves the tag: an item's counts of units,
 * free units and people waiting, where a unit stands, and a holding's days paid, its state and where its unit
 * stands, as a term is covered.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ItemTagsTest extends IncludedUnitsTestCase
{
    use GuardedWrites;

    /** What an admin who keeps items and their units, and reads who holds them, holds. */
    private const array KEEPER = [
        Permission::MembersItemCreate, Permission::MembersItemEdit, Permission::MembersItemUnitView, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit, Permission::MembersPersonView,
        Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersRecurringItemView,
    ];

    /**
     * Call an operation, as the base class does, forgetting the items' own form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ChangeItemRequest::class);
        $this->app->forgetInstance(ChangeItemUnitRequest::class);

        return $response;
    }

    public function test_each_write_of_an_item_or_a_unit_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        [, $other] = $this->signedIn(self::KEEPER);
        $unit = fn (): string => '/api/v1/itemUnits/'.$this->items->unit($this->items->item())->public_id;
        $moved = function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['location' => 'Moved '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $stored = static fn (string $read): array => [
            (array) DB::table(str_contains($read, '/itemUnits/') ? 'item_units' : 'items')->where('public_id', basename($read))->first(),
        ];

        $this->assertStaleRefusedAndCurrentTaken([
            'changeItem' => [
                'record' => fn (): string => '/api/v1/items/'.$this->items->item()->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['description' => 'Changed.'], $headers),
                'meanwhile' => $this->renamed($other),
                'stored' => $stored,
            ],
            'changeItemUnit' => ['record' => $unit, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['location' => 'The far wall'], $headers), 'meanwhile' => $moved, 'stored' => $stored],
            'retireItemUnit' => ['record' => $unit, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $moved, 'stored' => $stored],
        ], $as);
    }

    public function test_each_write_of_a_holding_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $admin] = $this->signedIn(self::KEEPER);
        [, $other] = $this->signedIn(self::KEEPER);
        // The other admin signs in again once the clock moves, as their second factor does not last.
        $renamed = function (string $read) use (&$other): void {
            $itemKey = $this->stored(RecurringItem::class)->where('public_id', basename($read))->value('item_id');
            ($this->renamed($other))('/api/v1/items/'.$this->stored(Item::class)->whereKey($itemKey)->value('public_id'));
        };
        $stored = static fn (string $read): array => [
            (array) DB::table('recurring_items')->where('public_id', basename($read))->first(),
            DB::table('unit_releases')->count(),
            DB::table('charges')->count(),
        ];

        $item = $this->items->item();
        $empty = $this->items->unit($item);
        $this->holdings->brought($this->people->person(), $this->yearly($item), $empty, -20);
        $this->assertStaleRefusedAndCurrentTaken(['confirmUnitEmpty' => [
            'record' => fn (): string => '/api/v1/itemUnits/'.$empty->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/confirmEmpty', null, $headers),
            'meanwhile' => function (string $read) use ($other): void {
                $this->callOperationFromRead('PATCH', $read, ['location' => 'Moved '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
            },
            'stored' => static fn (string $read): array => [(array) DB::table('item_units')->where('public_id', basename($read))->first(), DB::table('unit_releases')->count()],
        ]], $admin);

        $member = $this->member();
        [, $holder] = $this->signedIn(person: $member);
        $ended = $this->items->item();
        $this->items->unit($ended);
        $given = $this->holdings->given($member, $this->yearly($ended), $this->people->person());
        $this->assertStaleRefusedAndCurrentTaken(['endRecurringItem' => [
            'record' => fn (): string => '/api/v1/recurringItems/'.$given->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/end', null, $headers),
            'meanwhile' => $renamed,
            'stored' => $stored,
        ]], $holder);

        [$member, $lapsed] = $this->lapsed();
        $this->onDay(25);
        [, $holder] = $this->signedIn(person: $member);
        [, $other] = $this->signedIn(self::KEEPER);
        $this->assertStaleRefusedAndCurrentTaken(['renewRecurringItem' => [
            'record' => fn (): string => '/api/v1/recurringItems/'.$lapsed->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/renew', $this->shownRenewal(basename($read), $headers), $headers),
            'meanwhile' => $renamed,
            'stored' => $stored,
        ]], $holder);
    }

    public function test_units_taken_added_and_waited_for_leave_the_tag_of_their_item_and_of_a_units_row(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $read = '/api/v1/items/'.$item->public_id;
        $rows = $read.'/units';
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('units', 1)->assertJsonPath('freeUnits', 1)->assertJsonPath('waitlistLength', 0);
        // The unit's own row, wherever the list places it among the units added after it.
        $rowOf = fn (): array => (array) collect((array) $this->callOperation('GET', $rows, headers: $as)->assertStatus(200)->json('items'))->firstWhere('id', $unit->public_id);
        $row = $rowOf();
        $this->assertSame('free', $row['state'] ?? null);

        $this->holdings->brought($this->people->person(), $this->yearly($item), $unit);
        $this->assertInstanceOf(ItemWaitlistEntry::class, DB::transaction(fn (): object => $this->app->make(ItemWaitlists::class)->join($this->stored(Item::class)->whereKey($item->id)->sole(), $this->member())));

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('freeUnits', 0)->assertJsonPath('waitlistLength', 1);
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Its counts are worked out at each read.');
        $this->items->unit($item);
        $this->assertSame($before->json('etag'), $this->callOperation('GET', $read, headers: $as)->assertJsonPath('units', 2)->json('etag'), 'Its count of units is worked out at each read.');
        $held = $rowOf();
        $this->assertSame('paid', $held['state'] ?? null);
        $this->assertSame($row['etag'] ?? null, $held['etag'] ?? null, 'Where a unit stands is worked out at each read.');
    }

    public function test_a_term_covered_leaves_the_tag_of_its_holding_and_of_its_unit(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($membership, 50, 21);
        $this->onDay(21);
        [, $own] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn(self::KEEPER);
        $read = '/api/v1/recurringItems/'.$holding->public_id;
        $unit = '/api/v1/itemUnits/'.$this->stored(ItemUnit::class)->whereKey($this->stored(RecurringItem::class)->whereKey($holding->id)->value('item_unit_id'))->value('public_id');
        $before = $this->callOperation('GET', $read, headers: $own)->assertStatus(200)->assertJsonPath('paidThrough', $this->dayOf(20));
        $unitBefore = $this->callOperation('GET', $unit, headers: $admin)->assertStatus(200)->assertJsonPath('unit.state', 'overdue');

        $this->cover();

        $after = $this->callOperation('GET', $read, headers: $own)->assertStatus(200)->assertJsonPath('paidThrough', $this->dayOf(50));
        $this->assertNotSame($before->json('nextDueOn'), $after->json('nextDueOn'));
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Its days paid and its state are worked out at each read.');
        $unitAfter = $this->callOperation('GET', $unit, headers: $admin)->assertStatus(200)->assertJsonPath('unit.state', 'paid');
        $this->assertSame($unitBefore->json('etag'), $unitAfter->json('etag'), 'Where its unit stands is worked out at each read.');
    }

    /**
     * Another admin's change of an item's name, from its tag.
     *
     * @param  array<string, string>  $other  The other admin's headers.
     * @return \Closure(string): void
     */
    private function renamed(array $other): \Closure
    {
        return function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
    }

    /**
     * A holding of a unit included with a plan whose row was taken off, so it is renewed once its included
     * term has run out.
     *
     * @return array{0: Person, 1: RecurringItem} Its holder and the holding.
     */
    private function lapsed(): array
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);

        return [$member, $holding];
    }
}
