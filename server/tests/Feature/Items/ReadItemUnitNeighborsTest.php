<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemUnit;
use App\Services\Items\ItemUnits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readItemUnitNeighbors (docs/design.md ADM-1, SVC-12): a unit's place in the list of its item's units, the
 * oldest first, those not retired unless the retired ones alone are asked, as listing them gives it. The units on either side are those beside it
 * on the list's own pages, each named by its number, with its place and the list's total; every caller the list
 * answers steps through it, a personal token and an integration key as a person; every caller the list refuses
 * is refused here in the same words and counted the same; a unit of another item is answered as an id that
 * names nothing; and the read takes the list's filters.
 */
final class ReadItemUnitNeighborsTest extends ItemsTestCase
{
    public function test_the_units_on_either_side_are_those_beside_it_on_the_lists_own_pages_a_retired_one_holding_its_place(): void
    {
        $item = $this->items->item();
        $units = [$this->items->unit($item, 'A1'), $this->items->unit($item, 'A2'), $this->items->unit($item, 'A3')];
        $this->app->make(ItemUnits::class)->retire($units[1]);
        $this->items->unit($this->items->item(), 'B1');
        [$viewer, $asViewer] = $this->signedIn([Permission::MembersItemUnitView]);
        $ids = array_map(static fn (ItemUnit $unit): string => $unit->public_id, $units);

        $live = [$ids[0], $ids[2]];
        foreach (['a role that gives the permission' => $asViewer, 'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1], 'an integration key given it' => $this->keyWith([Permission::MembersItemUnitView])] as $who => $headers) {
            $this->assertSame($live, $this->assertStepsAsListed($item->public_id, $headers, $live, $who), "{$who}: the item's units not retired alone, the oldest first.");
        }
        $middle = $this->neighborsOf($item->public_id, $ids[1], $asViewer)->assertStatus(200);
        $this->assertSame(['A1', 'A3', false], [$middle->json('previous.name'), $middle->json('next.name'), $middle->json('inList')], 'A retired unit holds its place between the units the list gives, each named by its number.');
        $this->assertTrue($this->neighborsOf($item->public_id, $ids[1], $asViewer, '?retired=true')->assertStatus(200)->json('inList'), 'It is in the list of the retired ones.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_a_unit_of_another_item_is_none_and_the_read_takes_no_field(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $foreign = $this->items->unit($this->items->item());
        [, $as] = $this->signedIn([Permission::MembersItemUnitView]);
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn()[1], 403],
            'a person who may manage items alone' => [$this->signedIn([Permission::MembersItemEdit])[1], 403],
            'an integration key without it' => [$this->keyWith([Permission::MembersItemEdit]), 403],
        ];
        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($item->public_id, $unit->public_id, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }

        $none = $this->neighborsOf($item->public_id, $this->unknownId()->value, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($none->json('error'), $this->neighborsOf($item->public_id, $foreign->public_id, $as)->assertStatus(404)->json('error'), 'A unit of another item is answered as an id that names nothing.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/units/'.$unit->public_id."/neighbors?{$field}={$value}", headers: $as)
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the item's units from their start, two to a page, to their end, and hold each unit given to its
     * place: the rows on either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  string  $itemId  The item's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The units' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $itemId, array $headers, array $ids, string $case): array
    {
        $list = '/api/v1/items/'.$itemId.'/units?';
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                $walked[] = (string) ((array) $row)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', $list.'limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($ids as $id) {
            $place = array_search($id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$id} is listed.");
            $placed = $this->neighborsOf($itemId, $id, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A unit's place.
     *
     * @param  string  $itemId  The item's id.
     * @param  string  $unitId  The unit's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The list's filters, begun with `?`; empty for none.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $itemId, string $unitId, array $headers, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/items/'.$itemId.'/units/'.$unitId.'/neighbors'.$query, headers: $headers);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
