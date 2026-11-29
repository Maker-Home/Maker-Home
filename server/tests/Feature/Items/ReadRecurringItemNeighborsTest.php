<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\RecurringItems\ReadRecurringItemNeighborsRequest;
use App\Models\Items\Item;
use App\Models\People\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readRecurringItemNeighbors (docs/design.md ADM-1, SVC-7, R129, SEC-10, SEC-28): a holding's place in the list
 * of holdings, the oldest first, as listing them gives it, the people who hold one item among them. The holdings
 * on either side are those beside it on the list's own pages, each named by its holder's name, with its place
 * and the list's total; a holding the filters do not keep holds its place. It is given only to a caller who sees
 * the account and the name of every holder, a personal token and an integration key as a person; every caller
 * the list refuses is refused here, counted the same, and a caller the list answers with rows left out, who
 * does not see every holder's name, is refused too, naming the permission that would show it. A holding whose
 * holder the caller may not be given is refused as reading it refuses it. An unknown item is refused as the
 * list refuses it, an unknown id is not found, and the page's fields are refused.
 */
final class ReadRecurringItemNeighborsTest extends RecurringItemsTestCase
{
    /** What a caller who steps through holdings holds: the list, and every holder's account and name. */
    private const array EVERY_HOLDER = [Permission::MembersRecurringItemView, Permission::MembersMembershipView, Permission::MembersPersonView];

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
        $this->app->forgetInstance(ReadRecurringItemNeighborsRequest::class);

        return $response;
    }

    public function test_the_holdings_on_either_side_are_those_beside_it_on_the_lists_own_pages_for_each_caller_given_every_holder(): void
    {
        [$item, $held] = $this->heldItem();
        $other = $this->items->item(numbered: false);
        $elsewhere = $this->holdings->brought($this->people->person(), $this->yearly($other), null)->public_id;
        [$viewer, $asViewer] = $this->signedIn(self::EVERY_HOLDER);
        $callers = [
            'a role that gives every holder' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given them' => $this->keyWith(self::EVERY_HOLDER),
        ];
        $ofItem = '/api/v1/recurringItems?itemId='.$item->public_id;

        foreach ($callers as $who => $headers) {
            $walked = $this->assertStepsAsListed($ofItem, '?itemId='.$item->public_id, $headers, $held, $who);
            $this->assertSame($held, $walked, "{$who}: the item's holdings alone, the oldest first.");
        }
        $this->assertStepsAsListed('/api/v1/recurringItems', '', $asViewer, [...$held, $elsewhere], 'the whole list');

        $middle = $this->neighborsOf($held[1], '?itemId='.$item->public_id, $asViewer)->assertStatus(200);
        $names = DB::table('people')->whereIn('id', DB::table('recurring_items')->whereIn('public_id', [$held[0], $held[2]])->select('holder_person_id'))->orderBy('id')->pluck('display_name')->all();
        $this->assertSame($names, [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its holder\'s name, as the list\'s row names it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));

        $kept = $this->neighborsOf($held[1], '?itemId='.$item->public_id.'&billedBy=here', $asViewer)->assertStatus(200);
        $this->assertSame([$held[0], null, null, false], [$kept->json('previous.id'), $kept->json('next.id'), $kept->json('place'), $kept->json('inList')], 'A holding the filters do not keep holds its place among those they keep.');
    }

    public function test_every_caller_the_list_refuses_is_refused_as_it_refuses_them_and_a_caller_given_rows_left_out_is_refused_for_the_names(): void
    {
        [$item, $held, $holders] = $this->heldItem();
        $ofItem = '/api/v1/recurringItems?itemId='.$item->public_id;
        $neighbors = '/api/v1/recurringItems/'.$held[0].'/neighbors?itemId='.$item->public_id;
        [$viewer] = $this->signedIn(self::EVERY_HOLDER);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], self::EVERY_HOLDER);
        $atTheRecord = [
            'an admin who holds the list and not every holder\'s account' => $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersPersonView])[1],
        ];
        $refused = [
            'no credential' => [],
            'a person who holds nothing' => $this->signedIn()[1],
            'the holder themselves' => $this->signedIn(person: $holders[0])[1],
            'an integration key given another list' => $this->keyWith([Permission::MembersPersonView, Permission::MembersMembershipView]),
            'an admin whose powers are not live' => $lapsed['headers'],
            'a personal token narrowed to reading money, of a person given every holder' => $this->callers->withPersonalToken($viewer, [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'],
        ];
        foreach ([...$refused, ...$atTheRecord] as $who => $headers) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', $ofItem, headers: $headers);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $neighbors, headers: $headers);
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");

            $this->assertNotSame(200, $listed->getStatusCode(), "{$who}: the list refuses them.");
            $this->assertSame($listed->getStatusCode(), $placed->getStatusCode(), "{$who}: answered as the list answers them.");
            $this->assertSame([$listed->json('error.code'), $listed->json('error.permission')], [$placed->json('error.code'), $placed->json('error.permission')], "{$who}: refused as the list refuses them.");
            if (isset($atTheRecord[$who])) {
                $this->assertSame($this->callOperation('GET', '/api/v1/recurringItems/'.$held[0], headers: $headers)->json('error'), $placed->json('error'), "{$who}: in the words of reading the holding.");
            } else {
                $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: in the list's words.");
            }
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
        }

        [, $ownAccount] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersPersonView], person: $holders[1]);
        $listed = $this->callOperation('GET', $ofItem, headers: $ownAccount)->assertStatus(403);
        $this->assertSame($listed->json('error'), $this->neighborsOf($held[1], '?itemId='.$item->public_id, $ownAccount)->assertStatus(403)->json('error'), 'A holder who sees their own account alone is refused their own holding\'s place in the list\'s words.');

        [, $unnamed] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersMembershipView], person: $holders[2]);
        $this->callOperation('GET', $ofItem, headers: $unnamed)->assertStatus(200);
        foreach (['?itemId='.$item->public_id, ''] as $query) {
            $this->neighborsOf($held[2], $query, $unnamed)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view')
                ->assertJsonPath('error.message', 'You do not have permission to do that.');
        }
    }

    public function test_an_unknown_item_is_refused_as_the_list_refuses_it_an_unknown_id_is_not_found_and_the_page_is_refused(): void
    {
        [, $held] = $this->heldItem();
        [, $as] = $this->signedIn(self::EVERY_HOLDER);
        $unknownItem = '?itemId='.$this->unknownId()->value;
        $listed = $this->callOperation('GET', '/api/v1/recurringItems'.$unknownItem, headers: $as)->assertStatus(422);

        $this->assertSame($listed->json('error'), $this->neighborsOf($held[0], $unknownItem, $as)->assertStatus(422)->json('error'));
        $this->neighborsOf($this->unknownId()->value, '', $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'undeclared' => '1', 'state' => 'sideways'] as $field => $value) {
            $this->neighborsOf($held[0], "?{$field}={$value}", $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * An item and three holdings of it, each a different person's: one given by an admin, then two an import
     * brought, the oldest first.
     *
     * @return array{0: Item, 1: list<string>, 2: list<Person>} The item, the holdings' ids, and their holders.
     */
    private function heldItem(): array
    {
        $item = $this->items->item();
        $term = $this->yearly($item);
        $units = [$this->items->unit($item), $this->items->unit($item), $this->items->unit($item)];
        $holders = [$this->member(), $this->people->withSignIn(), $this->people->withSignIn()];
        $given = $this->holdings->given($holders[0], $term, $this->people->person());
        $brought = [$this->holdings->brought($holders[1], $term, $units[1]), $this->holdings->brought($holders[2], $term, $units[2])];

        return [$item, [$given->public_id, $brought[0]->public_id, $brought[1]->public_id], $holders];
    }

    /**
     * Walk the list from its start, two to a page, until the page that passes the holdings given, and hold each
     * of them to its place: the rows on either side, its place, the list's total, and an answer that is not
     * stored.
     *
     * @param  string  $list  The list's path, with its filters from `?` where any.
     * @param  string  $query  The same filters for the read, from `?`; empty for none.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The holdings' ids, the oldest first.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $list, string $query, array $headers, array $ids, string $case): array
    {
        $joiner = str_contains($list, '?') ? '&' : '?';
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.$joiner.'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                $walked[] = (string) ((array) $row)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', $list.$joiner.'limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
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
     * A holding's place.
     *
     * @param  string  $holdingId  The holding's id.
     * @param  string  $query  The filters, from `?`; empty for none.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $holdingId, string $query, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/recurringItems/'.$holdingId.'/neighbors'.$query, headers: $headers);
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
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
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
