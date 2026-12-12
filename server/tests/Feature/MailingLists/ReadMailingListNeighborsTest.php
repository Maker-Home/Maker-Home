<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\GrantLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * readMailingListNeighbors (docs/design.md ADM-1, MSG-3): a mailing list's place in the list of mailing lists,
 * the first made first, as listing the lists gives it to the caller. The lists on either side are those beside
 * it on the list's own pages, under the list's filter, with its place and the list's total, each named by its
 * name, and one the filter does not keep holds its place outside the list. A caller who views every list
 * steps through every list; anyone else, a role held under a limit to some lists among them, steps through the
 * lists that take a sign-up alone, and a list outside that sight is refused as reading it refuses it, and
 * counted the same. An id that names no list is answered as reading it answers it, and counted the same.
 */
final class ReadMailingListNeighborsTest extends MailingListsTestCase
{
    public function test_the_lists_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_its_filter(): void
    {
        $first = $this->lists->subscribed()->public_id;
        $closed = $this->lists->subscribed(openToPublic: false)->public_id;
        $computed = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding))->public_id;
        [, $viewer] = $this->signedIn([Permission::MessagesMailingListView]);

        $walked = $this->assertStepsAsListed($viewer, '', [$first, $closed, $computed]);
        $this->assertSame([$first, $closed, $computed], array_slice($walked, (int) array_search($first, $walked, true), 3), 'The first made first.');
        $this->assertStepsAsListed($viewer, '&takesSignUps=false', [$closed, $computed]);

        $kept = $this->neighborsOf($first, $viewer, '?takesSignUps=false')->assertStatus(200);
        $this->assertSame([false, null], [$kept->json('inList'), $kept->json('place')], 'One the filter does not keep holds its place outside the list.');
        $middle = $this->neighborsOf($closed, $viewer)->assertStatus(200);
        $this->assertSame([$this->nameOf($first), $this->nameOf($computed)], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
    }

    public function test_each_caller_steps_through_the_lists_the_list_gives_them_and_one_outside_is_refused_as_reading_it_is(): void
    {
        $open = $this->lists->subscribed()->public_id;
        $mine = $this->lists->subscribed(openToPublic: false);
        $alsoOpen = $this->lists->subscribed()->public_id;
        [$viewer, $asViewer] = $this->signedIn([Permission::MessagesMailingListView]);
        $every = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListView])),
        ];
        foreach ($every as $who => $headers) {
            $this->assertStepsAsListed($headers, '', [$open, $mine->public_id, $alsoOpen], $who);
        }

        [$limited, $asLimited] = $this->signedIn();
        $this->grantPermissions($limited, [Permission::MessagesMailingListView, Permission::MessagesMailingListEdit, Permission::MessagesBroadcastSend], new GrantLimit(HoldingLimitType::MailingList, $mine->public_id));
        $signUpsAlone = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn()[1], 403],
            'an integration key without it' => [KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListMemberView])), 403],
            'a role held under a limit to that list' => [$asLimited, 403],
        ];
        foreach ($signUpsAlone as $who => [$headers, $status]) {
            $walked = $this->assertStepsAsListed($headers, '', [$open, $alsoOpen], $who);
            $this->assertNotContains($mine->public_id, $walked, "{$who}: the list gives them the lists that take a sign-up alone.");
            $placed = $this->neighborsOf($open, $headers)->assertStatus(200);
            $this->assertNotSame($mine->public_id, $placed->json('next.id'), "{$who}: no neighbor is a list outside their sight.");

            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/mailingLists/'.$mine->public_id, headers: $headers)->assertStatus($status);
            $countedByRead = $this->refusalsCounted() - $before;
            $refused = $this->neighborsOf($mine->public_id, $headers)->assertStatus($status);

            $this->assertSame($read->json('error'), $refused->json('error'), "{$who}: refused as reading the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $refused->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: counted as reading it counts it.");
        }
    }

    public function test_an_unknown_id_is_answered_as_reading_it_answers_it_alike_with_a_list_outside_sight_and_the_read_takes_no_field_of_a_page(): void
    {
        $list = $this->lists->subscribed()->public_id;
        $closed = $this->lists->subscribed(openToPublic: false)->public_id;
        [, $as] = $this->signedIn([Permission::MessagesMailingListView]);
        $callers = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn()[1], 403],
            'a viewer of every list' => [$as, 404],
        ];
        foreach ($callers as $who => [$headers, $status]) {
            foreach (['an unknown id' => $this->unknownId()->value, 'a list outside sight' => $closed] as $what => $id) {
                if ($what === 'a list outside sight' && $status === 404) {
                    continue;
                }
                $before = $this->refusalsCounted();
                $read = $this->callOperation('GET', '/api/v1/mailingLists/'.$id, headers: $headers)->assertStatus($status);
                $countedByRead = $this->refusalsCounted() - $before;
                $placed = $this->neighborsOf($id, $headers)->assertStatus($status);
                $this->assertSame($read->json('error'), $placed->json('error'), "{$who}, {$what}: answered as reading it answers it.");
                $this->assertSame($countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}, {$what}: counted as reading it counts it.");
            }
        }
        $this->assertSame($this->neighborsOf($closed, $callers['a person without the permission'][0])->json('error'), $this->neighborsOf($this->unknownId()->value, $callers['a person without the permission'][0])->json('error'), 'An unknown id and a list outside sight are answered alike.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->neighborsOf($list, $as, "?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Read the caller's whole list under a filter, and hold each list given to its place: the rows on either
     * side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filter, begun with `&`; empty for none.
     * @param  list<string>  $lists  The lists' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the list gave, in order.
     */
    private function assertStepsAsListed(array $headers, string $filter, array $lists, string $case = 'a viewer'): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/mailingLists?limit=200'.$filter.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $walked = [...$walked, ...array_map(strval(...), array_column((array) $page->json('items'), 'id'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $total = (int) $this->callOperation('GET', '/api/v1/mailingLists?limit=1&returnTotalSize=true'.$filter, headers: $headers)->assertStatus(200)->json('totalSize');
        $query = $filter === '' ? '' : '?'.substr($filter, 1);
        foreach ($lists as $list) {
            $place = array_search($list, $walked, true);
            $this->assertIsInt($place, "{$case}: {$list} is listed.");
            $placed = $this->neighborsOf($list, $headers, $query)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$list}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$list}.");
            $this->assertSame([$place + 1, $total, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')], "{$case}: the place of {$list}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A list's place.
     *
     * @param  string  $listId  The list's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The query, begun with `?`; empty for none.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $listId, array $headers, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/mailingLists/'.$listId.'/neighbors'.$query, headers: $headers);
    }

    /**
     * A list's name, as it is on record.
     *
     * @param  string  $listId  The list's id.
     */
    private function nameOf(string $listId): string
    {
        return (string) DB::table('mailing_lists')->where('public_id', $listId)->value('name');
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
