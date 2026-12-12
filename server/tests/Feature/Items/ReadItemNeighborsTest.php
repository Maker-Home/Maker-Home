<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ReadItemNeighborsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readItemNeighbors (docs/design.md ADM-1, SVC-1, SVC-13): an item's place in the list of the Store, the oldest
 * first, as listing the items gives it. The items on either side are those beside it on the list's own pages,
 * each named by its name, with its place and the list's total: every item to a caller who may manage items, a
 * personal token and an integration key as a person, and to anyone else the items offered that the Store shows
 * alone; an item the list does not keep holds its place, and so does one the filter keeps out. An item not offered
 * is refused to a caller who may not manage items exactly as reading it is refused; an unknown id is not found,
 * and the page's fields are refused.
 */
final class ReadItemNeighborsTest extends ItemsTestCase
{
    /**
     * Call an operation, forgetting the read's form request after it.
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
        $this->app->forgetInstance(ReadItemNeighborsRequest::class);

        return $response;
    }

    public function test_the_items_on_either_side_are_those_beside_it_on_the_lists_own_pages_as_each_caller_is_given_the_list(): void
    {
        [$manager, $asManager] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $offered = $this->items->item();
        $withdrawn = $this->items->item();
        $hidden = $this->items->item();
        $gift = $this->items->donation();
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$withdrawn->public_id, ['offered' => false], $asManager)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$hidden->public_id, ['shownInStore' => false], $asManager)->assertStatus(200);
        $made = [$offered->public_id, $withdrawn->public_id, $hidden->public_id, $gift->public_id];
        [, $member] = $this->signedIn();

        foreach (['a person who may manage items' => $asManager, 'a personal token of that person' => $this->signedInWithPersonalToken(person: $manager)[1], 'an integration key given it' => $this->keyWith([Permission::MembersItemEdit])] as $who => $headers) {
            $walked = $this->assertStepsAsListed('', $headers, $made, $who);
            $this->assertSame($made, array_slice($walked, -4), "{$who}: every item, the oldest first.");
        }
        foreach (['a visitor' => [], 'a member' => $member] as $who => $headers) {
            $walked = $this->assertStepsAsListed('', $headers, [$offered->public_id, $gift->public_id], $who);
            $this->assertSame([$offered->public_id, $gift->public_id], array_slice($walked, -2), "{$who}: only the items offered that the Store shows.");
            $kept = $this->neighborsOf($hidden->public_id, '', $headers)->assertStatus(200);
            $this->assertSame([$offered->public_id, $gift->public_id, null, false], [$kept->json('previous.id'), $kept->json('next.id'), $kept->json('place'), $kept->json('inList')], "{$who}: an item offered that the Store does not show holds its place.");
        }
        $this->assertStepsAsListed('?donation=true', [], [$gift->public_id], 'the donations');
        $this->assertSame([null, false], [$this->neighborsOf($offered->public_id, '?donation=true', [])->json('place'), $this->neighborsOf($offered->public_id, '?donation=true', [])->json('inList')], 'An item the filter keeps out holds its place.');

        $middle = $this->neighborsOf($withdrawn->public_id, '', $asManager)->assertStatus(200);
        $this->assertSame([$offered->name, $hidden->name], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
    }

    public function test_an_item_not_offered_is_refused_as_reading_it_refuses_it_and_an_unknown_id_and_the_page_are_refused(): void
    {
        [, $asManager] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $withdrawn = $this->items->item();
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$withdrawn->public_id, ['offered' => false], $asManager)->assertStatus(200);
        [, $member] = $this->signedIn();

        foreach (['a visitor' => [], 'a member' => $member] as $who => $headers) {
            $read = $this->callOperation('GET', '/api/v1/items/'.$withdrawn->public_id, headers: $headers)->assertStatus(403);
            $placed = $this->neighborsOf($withdrawn->public_id, '', $headers)->assertStatus(403);
            $this->assertSame($read->json('error'), $placed->json('error'), "{$who}: refused as reading the item refuses it.");
            $this->assertSame('members.item.edit', $placed->json('error.permission'));
        }
        $this->neighborsOf($withdrawn->public_id, '', $asManager)->assertStatus(200);

        $unknown = $this->unknownId()->value;
        $this->assertSame($this->callOperation('GET', '/api/v1/items/'.$unknown)->assertStatus(404)->json('error'), $this->neighborsOf($unknown, '', [])->assertStatus(404)->assertJsonPath('error.code', 'notFound')->json('error'), 'An unknown id is answered as reading it answers it.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'undeclared' => '1', 'donation' => 'maybe'] as $field => $value) {
            $this->neighborsOf($withdrawn->public_id, "?{$field}={$value}", $asManager)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the list from its start, fifty to a page, to its end, so a visitor's walk stays under the rate of public
     * reading where earlier tests left items, and hold each item given to its place: the rows
     * on either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  string  $query  The filters, from `?`; empty for none.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The items' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $query, array $headers, array $ids, string $case): array
    {
        $list = '/api/v1/items'.($query === '' ? '?' : $query.'&');
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'limit=50'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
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
            $placed = $this->neighborsOf($id, $query, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * An item's place.
     *
     * @param  string  $itemId  The item's id.
     * @param  string  $query  The filters, from `?`; empty for none.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $itemId, string $query, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/items/'.$itemId.'/neighbors'.$query, headers: $headers);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, ...$permissions]);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }
}
