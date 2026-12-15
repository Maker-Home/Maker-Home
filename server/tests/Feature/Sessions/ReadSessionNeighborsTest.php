<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Memberships\Membership;
use App\Models\Sessions\Session;
use Database\Fixtures\SessionFixture;
use Tests\Support\Lists\OrganizationDays;

/**
 * readSessionNeighbors (docs/design.md ADM-1, R526, API-25): a session's place in the list of sessions under the
 * list's own span, states and filters, by start, as listing sessions gives it to the caller. The
 * sessions on either side are those beside it on the list's own pages, with two that start at the same
 * moment, and a draft and a private session among them where the states ask for them; a session the filter no
 * longer keeps keeps its place; a category that is not on file keeps nothing; a span of a year places an
 * session as the list of a caller who reads every session lists it; the call is refused as the
 * list is, and to a caller who does not read every session; the list and the neighbors filtered to one run keep
 * its sessions alone, the filter refused to a caller who does not read every session and giving one who does its
 * drafts and private sessions; and the old path is no operation's.
 */
final class ReadSessionNeighborsTest extends SessionsTestCase
{
    /** A session a person just comes to, which asks for no prices. */
    private const array FREE = ['registration' => SessionRegistration::None];

    /** Every state an admin's list asks for where its own filter of states is not set. */
    private const string EVERY_STATE = 'state=draft,published,private,canceled';

    public function test_the_events_on_either_side_are_those_beside_it_on_the_lists_own_pages_a_draft_and_a_private_event_among_them(): void
    {
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $category = $this->ground->category();
        foreach ([['Later', 4], ['Soonest', 1], ['Same one', 3], ['Same two', 3]] as [$title, $days]) {
            $this->sessions->event($title, [$category], SessionFixture::area($this->ground->area()), $this->at($days), self::FREE);
        }
        $this->sessions->event('Draft', [$category], null, $this->at(2), publish: false);
        $this->sessions->event('Private', [$category], SessionFixture::area($this->ground->area()), $this->at(5), ['private' => true, ...self::FREE], publish: false);
        $query = 'categoryId='.$category->id.'&'.self::EVERY_STATE;
        $listed = $this->listedIds('/api/v1/sessions?'.$query, $as);
        $this->assertCount(6, $listed);
        $this->assertCount(4, $this->listedIds('/api/v1/sessions?categoryId='.$category->id, $as), 'With no state the list is the calendar, which holds neither the draft nor the private event.');

        foreach ($listed as $place => $id) {
            $placed = $this->callOperation('GET', "/api/v1/sessions/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

            $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the event at {$place}.");
            $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the event at {$place}.");
            $this->assertSame([$place + 1, 6, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
        }
        $this->assertSame('Soonest', $this->callOperation('GET', "/api/v1/sessions/{$listed[1]}/neighbors?{$query}", headers: $as)->json('previous.name'), 'A neighbor is named by its title.');
        $this->assertSame('Draft', $this->callOperation('GET', "/api/v1/sessions/{$listed[2]}/neighbors?{$query}", headers: $as)->json('previous.name'), 'A draft is a neighbor where the states ask for it.');
    }

    public function test_an_event_the_filter_no_longer_keeps_keeps_its_place_and_a_category_not_on_file_keeps_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $category = $this->ground->category();
        $area = SessionFixture::area($this->ground->area());
        $first = $this->sessions->event('First', [$category], $area, $this->at(1), self::FREE);
        $draft = $this->sessions->event('Draft', [$category], null, $this->at(2), publish: false);
        $last = $this->sessions->event('Last', [$category], $area, $this->at(3), self::FREE);

        $left = $this->callOperation('GET', "/api/v1/sessions/{$draft->public_id}/neighbors?categoryId={$category->id}&state=published", headers: $as)->assertStatus(200);
        $nowhere = $this->callOperation('GET', "/api/v1/sessions/{$first->public_id}/neighbors?categoryId=".$this->unknownId()->value, headers: $as)->assertStatus(200);

        $this->assertSame([$first->public_id, $last->public_id, false, null, 2], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place'), $left->json('totalSize')]);
        $this->assertSame([null, null, false, null, 0], [$nowhere->json('previous'), $nowhere->json('next'), $nowhere->json('inList'), $nowhere->json('place'), $nowhere->json('totalSize')]);
    }

    public function test_a_preset_lists_and_places_what_its_two_days_list(): void
    {
        $category = $this->ground->category();
        $area = SessionFixture::area($this->ground->area());
        $this->sessions->event('Days ago', [$category], $area, $this->at(1), self::FREE);
        $yesterday = $this->sessions->event('Yesterday', [$category], $area, $this->at(3), self::FREE);
        $this->sessions->event('Later', [$category], $area, $this->at(10), self::FREE);
        $this->travel(4)->days();
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $days = $this->app->make(OrganizationDays::class);
        $query = 'categoryId='.$category->id.'&'.self::EVERY_STATE;

        $lastWeek = $this->listedIds("/api/v1/sessions?{$query}&datePreset=last7Days", $as);
        $this->assertCount(2, $lastWeek);
        $this->assertSame($this->listedIds("/api/v1/sessions?{$query}&from={$days->day(-6)}&until={$days->day()}", $as), $lastWeek);
        $this->assertSame([$yesterday->public_id], $this->listedIds("/api/v1/sessions?{$query}&datePreset=yesterday", $as));
        $placed = $this->callOperation('GET', "/api/v1/sessions/{$yesterday->public_id}/neighbors?{$query}&datePreset=last7Days", headers: $as)->assertStatus(200);
        $this->assertSame($this->callOperation('GET', "/api/v1/sessions/{$yesterday->public_id}/neighbors?{$query}&from={$days->day(-6)}&until={$days->day()}", headers: $as)->json(), $placed->json());
        $this->assertSame(2, $placed->json('totalSize'));
    }

    public function test_a_span_of_a_year_places_an_event_as_the_list_of_a_caller_who_reads_every_event_lists_it(): void
    {
        $category = $this->ground->category();
        $area = SessionFixture::area($this->ground->area());
        $first = $this->sessions->event('First', [$category], $area, $this->at(10), self::FREE);
        $middle = $this->sessions->event('Middle', [$category], $area, $this->at(200), self::FREE);
        $last = $this->sessions->event('Last', [$category], $area, $this->at(300), self::FREE);
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $query = 'categoryId='.$category->id.'&from='.$this->at(0)->format('Y-m-d').'&until='.$this->at(365)->format('Y-m-d');

        $this->assertSame([$first->public_id, $middle->public_id, $last->public_id], $this->listedIds('/api/v1/sessions?'.$query, $as));
        $placed = $this->callOperation('GET', "/api/v1/sessions/{$middle->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);
        $this->assertSame([$first->public_id, $last->public_id, 2, 3], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('place'), $placed->json('totalSize')]);
    }

    public function test_the_list_and_the_neighbors_filtered_to_one_run_keep_its_events_alone(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $first = $this->sessions->event('Run night', [$category], self::elsewhere(), $this->at(3), self::FREE);
        $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'daily', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $this->sessions->event('Not of the run', [$category], self::elsewhere(), $this->at(4), self::FREE);
        $run = [$first->public_id, ...array_map(static fn (Session $session): string => (string) $session->public_id, $this->stored(Session::class)->where('first_of_run_session_id', $first->id)->orderBy('id')->get()->all())];
        $query = 'firstOfRunId='.$first->public_id;

        $this->assertSame($run, $this->listedIds('/api/v1/sessions?'.$query, $as));
        $this->assertSame($run, $this->listedIds('/api/v1/sessions?'.$query.'&search=RUN', $as), 'The search keeps a run whose name holds its words.');
        $this->assertSame([], $this->listedIds('/api/v1/sessions?'.$query.'&search=basics', $as));
        $placed = $this->callOperation('GET', "/api/v1/sessions/{$run[1]}/neighbors?{$query}", headers: $as)->assertStatus(200);
        $this->assertSame([$run[0], $run[2], 3], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('totalSize')]);
        $this->assertSame([], $this->listedIds('/api/v1/sessions?firstOfRunId='.$this->unknownId()->value, $as));
    }

    public function test_the_list_filtered_to_one_run_is_refused_to_a_caller_who_does_not_read_every_event_and_gives_one_who_does_its_drafts_and_private_events(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $forMembers = $this->sessions->event('Members run night', [$category], self::elsewhere(), $this->at(3), ['audience' => ProgramAudience::Members, ...self::FREE]);
        $this->callOperation('POST', '/api/v1/sessions/'.$forMembers->public_id.'/repeat', ['recurrence' => ['frequency' => 'daily', 'count' => 2]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $draft = $this->sessions->event('Draft run night', [$category], null, $this->at(2), publish: false);
        $private = $this->sessions->event('Private run night', [$category], SessionFixture::area($this->ground->area()), $this->at(5), ['private' => true, ...self::FREE], publish: false);
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([[], $nonmember, $member] as $caller) {
            $this->callOperation('GET', '/api/v1/sessions?firstOfRunId='.$forMembers->public_id, headers: $caller)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.session.view');
        }
        $this->assertCount(2, $this->listedIds('/api/v1/sessions?firstOfRunId='.$forMembers->public_id, $as));
        foreach ([$draft, $private] as $session) {
            $this->assertSame([$session->public_id], $this->listedIds('/api/v1/sessions?firstOfRunId='.$session->public_id.'&'.self::EVERY_STATE, $as));
        }
    }

    public function test_the_call_refuses_what_the_list_refuses_and_a_caller_who_does_not_read_every_event(): void
    {
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        [, $member] = $this->signedIn();
        $session = $this->sessions->event('Guarded', [$this->ground->category()], null, $this->at(5), publish: false);
        $path = "/api/v1/sessions/{$session->public_id}/neighbors";

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $path, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/sessions/'.$this->unknownId()->value.'/neighbors', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $path.'?from='.$this->at(2)->format('Y-m-d').'&until='.$this->at(1)->format('Y-m-d'), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperation('GET', $path.'?cursor=abc', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_the_old_paths_of_the_admins_read_and_neighbors_are_no_operations(): void
    {
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $session = $this->sessions->event('Old', [$this->ground->category()], null, $this->at(5), publish: false);

        foreach (["/api/v1/managedSessions/{$session->public_id}", "/api/v1/managedSessions/{$session->public_id}/neighbors"] as $path) {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound')->assertJsonPath('error.message', 'That was not found.');
        }
    }

    /**
     * The ids of the list of sessions, every page of two followed.
     *
     * @param  string  $list  The list's address, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listedIds(string $list, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
