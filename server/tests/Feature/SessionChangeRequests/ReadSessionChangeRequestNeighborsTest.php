<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readSessionChangeRequestNeighbors (docs/design.md ADM-1, EVT-11): a request's place in the list of its class's
 * requests, the newest first, as listing them gives it: the critical test set, since it carries the list's
 * permission and shows an instructor their own requests alone. The requests on either side are those beside it
 * on the list's own pages, with its place and the list's total, each named by its session's title; every type of
 * caller the list answers steps through what the list gives them, page by page, a personal token as its person
 * and an integration key that holds the permission through every one; an instructor of the class steps through
 * the requests they asked alone, and another instructor's, between two of theirs, is never a neighbor and never
 * counted; the path's request asked by another instructor, or of another class, is not found in the words of
 * reading it; every caller the list refuses is refused in the same words and counted the same; and the call is
 * refused for an id that names nothing and for a field, since the list takes no filter.
 */
final class ReadSessionChangeRequestNeighborsTest extends SessionChangeRequestsTestCase
{
    public function test_the_requests_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $admin = $this->sessionsAdmin();
        $made = $this->requestsOf($session, [$this->signedIn(person: $teacher)[1]], 5, $admin);

        $walked = $this->assertStepsAsListed($session, $admin, $made, 'an admin');

        $this->assertSame(array_reverse($made), $walked, 'The newest first.');
        $second = $this->neighborsOf($session, $made[3], $admin)->assertStatus(200);
        $title = (string) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/changeRequests', headers: $admin)->json('items.0.session.name');
        $this->assertNotSame('', $title);
        $this->assertSame([$made[4], $made[2], $title, $title], [$second->json('previous.id'), $second->json('next.id'), $second->json('previous.name'), $second->json('next.name')], 'A neighbor is named by its class\'s title, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $second->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_requests_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $admin = $this->sessionsAdmin();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $made = $this->requestsOf($session, [$asTeacher], 4, $admin);
        [$viewer, $asViewer] = $this->signedIn([Permission::EventsSessionChangeRequestView]);
        $callers = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => $this->keyWith([Permission::EventsSessionChangeRequestView]),
            'an admin who runs events' => $admin,
            'the instructor who asked them' => $asTeacher,
            'a personal token of the instructor' => $this->signedInWithPersonalToken(person: $teacher)[1],
        ];

        foreach ($callers as $who => $headers) {
            $this->assertSame(array_reverse($made), $this->assertStepsAsListed($session, $headers, $made, $who), "{$who} steps through the requests the list gives them.");
        }
    }

    public function test_an_instructor_of_the_class_steps_through_the_requests_they_asked_alone(): void
    {
        [$session, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($session, [$first, $second]);
        $admin = $this->sessionsAdmin();
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        // Asked in turn: the first's, the second's, the first's, the second's, the first's.
        $made = $this->requestsOf($session, [$asFirst, $asSecond], 5, $admin);
        $firsts = [$made[0], $made[2], $made[4]];

        $this->assertSame(array_reverse($firsts), $this->assertStepsAsListed($session, $asFirst, $firsts, 'the first instructor'));
        $this->assertSame([$made[3], $made[1]], $this->assertStepsAsListed($session, $asSecond, [$made[1], $made[3]], 'the second instructor'));
        $middle = $this->neighborsOf($session, $made[2], $asFirst)->assertStatus(200);
        $this->assertSame([$made[4], $made[0], 2, 3], [$middle->json('previous.id'), $middle->json('next.id'), $middle->json('place'), $middle->json('totalSize')], 'The other instructor\'s requests on either side are passed over and not counted.');
        $this->assertSame(5, $this->neighborsOf($session, $made[2], $admin)->json('totalSize'));
    }

    public function test_the_paths_request_another_instructor_asked_or_of_another_class_is_not_found_in_the_words_of_reading_it(): void
    {
        [$session, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($session, [$first, $second]);
        $admin = $this->sessionsAdmin();
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        [$theirs] = $this->requestsOf($session, [$asSecond], 1, $admin);
        [$other, $otherTeacher] = $this->taughtClass();
        [$elsewhere] = $this->requestsOf($other, [$this->signedIn(person: $otherTeacher)[1]], 1, $admin);

        $read = $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$theirs, headers: $asFirst)->assertStatus(403);
        $placed = $this->neighborsOf($session, $theirs, $asFirst)->assertStatus(403);
        $this->assertSame($read->json('error'), $placed->json('error'), 'Another instructor\'s request is refused as reading it refuses it.');
        $this->assertSame(['error'], array_keys((array) $placed->json()));

        $unknown = $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$this->unknownId()->value, headers: $admin)->assertStatus(404);
        $this->assertSame($unknown->json('error'), $this->neighborsOf($session, $elsewhere, $admin)->assertStatus(404)->json('error'), 'A request of another class is answered as one that is not there.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [$made] = $this->requestsOf($session, [$this->signedIn(person: $teacher)[1]], 1, $this->sessionsAdmin());
        [$viewer] = $this->signedIn([Permission::EventsSessionChangeRequestView]);
        $narrowed = $this->callers->withPersonalToken($viewer, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantPermissionsTo($lapsed['person'], [Permission::EventsSessionChangeRequestView]);
        $callers = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn()[1], 403],
            'a person who may only decide requests' => [$this->signedIn([Permission::EventsSessionChangeRequestDecline])[1], 403],
            'a personal token whose person lacks it' => [$this->signedInWithPersonalToken()[1], 403],
            'an integration key without it' => [$this->keyWith([Permission::EventsSessionChangeRequestListView]), 403],
            'an admin whose powers are not live' => [$lapsed['headers'], 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$narrowed, 403],
        ];

        foreach ($callers as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/changeRequests', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($session, $made, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($session, $made, $this->signedIn()[1])->assertJsonPath('error.permission', 'events.sessionChangeRequest.view');
        $this->neighborsOf($session, $made, $narrowed)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_an_unknown_request_is_not_found_and_the_read_takes_no_field(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $admin = $this->sessionsAdmin();
        [$made] = $this->requestsOf($session, [$this->signedIn(person: $teacher)[1]], 1, $admin);
        $path = '/api/v1/sessions/'.$session->public_id.'/changeRequests/'.$made.'/neighbors';

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/changeRequests/'.$this->unknownId()->value.'/neighbors', headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'createdAt'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the class's list from its start, two to a page, to its end, and hold each request given to its
     * place: the rows on either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $requests  The requests the caller is to be given, by their ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(Session $session, array $headers, array $requests, string $case): array
    {
        $list = '/api/v1/sessions/'.$session->public_id.'/changeRequests';
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', $list.'?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        $this->assertSame(count($walked), $total, "{$case}: the list's total.");
        foreach ($requests as $request) {
            $place = array_search($request, $walked, true);
            $this->assertIsInt($place, "{$case}: {$request} is listed.");
            $placed = $this->neighborsOf($session, $request, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$request}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$request}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$request}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * Requests to cancel a class asked one after another, each declined before the next is asked, since a
     * class has one waiting at a time, so the last is the newest.
     *
     * @param  Session  $session  The class.
     * @param  list<array<string, string>>  $askers  The headers of the instructors who ask, in turn.
     * @param  int  $count  How many.
     * @param  array<string, string>  $admin  The headers of an admin who declines them.
     * @return list<string> Their ids, the oldest first.
     */
    private function requestsOf(Session $session, array $askers, int $count, array $admin): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $askers[$i % count($askers)])->assertStatus(201)->json('id');
            $this->decline($id, $admin)->assertStatus(200);
            $made[] = $id;
        }

        return $made;
    }

    /**
     * A request's place.
     *
     * @param  Session  $session  The class.
     * @param  string  $requestId  The request's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(Session $session, string $requestId, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/changeRequests/'.$requestId.'/neighbors', headers: $headers);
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
