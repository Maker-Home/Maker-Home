<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaPlace;
use Database\Fixtures\SessionFixture;
use Tests\ApiTestCase;

/**
 * The events part's search source (docs/design.md ADM-13, D212, EVT-2), through the whole API layer and
 * the real records: who finds a session and by what, as each one's own list gives it, what a line says, that
 * no line carries a fact that manages a session, and that the copy follows each change.
 */
final class SessionsSearchSourceTest extends RealSourcesTestCase
{
    public function test_a_draft_and_a_private_event_planted_as_published_give_no_line_but_to_an_admin_who_sees_every_event(): void
    {
        [, $member] = $this->member();
        [, $nonmember] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $sessionsAdmin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $word = $this->word();
        $draft = $this->event("Tinkering {$word} draft", publish: false);
        $private = $this->event("Tinkering {$word} private", ['private' => true, 'registration' => SessionRegistration::None], publish: false);
        $this->drain();
        foreach ([$draft, $private] as $session) {
            $this->planted(SearchGroup::Sessions, $session->public_id, ['title' => "Tinkering {$word} ".($session->is($draft) ? 'draft' : 'private'), 'about' => [], 'aboutForAnyone' => [], 'published' => true, 'private' => false, 'endsAt' => CarbonImmutable::now()->getTimestamp() + 86400 * 30]);
        }

        foreach ([$member, $nonmember, $narrowAdmin] as $caller) {
            $this->assertFindsNothing("tinkering {$word}", $caller, SearchGroup::Sessions);
        }
        $this->assertEqualsCanonicalizing([$draft->public_id, $private->public_id], $this->foundIn("tinkering {$word}", $sessionsAdmin, SearchGroup::Sessions));
    }

    public function test_an_event_for_members_is_found_whole_by_a_member_and_by_its_title_alone_by_anyone_else(): void
    {
        [, $member] = $this->member();
        [, $nonmember] = $this->signedIn();
        $title = $this->word();
        $about = $this->word();
        $area = $this->ground->area('Soldering bench');
        $session = $this->event("Social {$title}", ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None, 'description' => "Bring a {$about} along."], SessionFixture::area($area));
        $this->drain();

        $whole = $this->lines(SearchGroup::Sessions, $about, $member)->assertStatus(200);
        $short = $this->lines(SearchGroup::Sessions, $title, $nonmember)->assertStatus(200);

        $this->assertSame([$session->public_id], array_column((array) $whole->json('items'), 'id'));
        $this->assertStringContainsString($area->name, (string) $whole->json('items.0.detail.text'), 'A member is shown the place.');
        $this->assertSame([$session->public_id], array_column((array) $short->json('items'), 'id'));
        $this->assertStringNotContainsString($area->name, (string) $short->json('items.0.detail.text'), 'The short form gives no place.');
        $this->assertSame(['text' => "Social {$title}", 'marks' => [['start' => 7, 'length' => mb_strlen($title)]]], ApiTestCase::withoutTags($short->json('items.0.title')));
        $this->assertFindsNothing($about, $nonmember, SearchGroup::Sessions);
        $this->assertFindsNothing('soldering bench', $nonmember, SearchGroup::Sessions);
    }

    public function test_an_admin_who_reads_every_event_is_shown_a_members_drafts_place_and_no_line_carries_a_fact_that_manages_an_event(): void
    {
        [, $member] = $this->member();
        [, $sessionsAdmin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $word = $this->word();
        $area = $this->ground->area('Paint booth');
        $draft = $this->event("Spray {$word} draft", ['audience' => ProgramAudience::Members], SessionFixture::area($area), publish: false);
        $open = $this->event("Spray {$word} open");
        $this->drain();

        $forAdmin = $this->lines(SearchGroup::Sessions, "spray {$word}", $sessionsAdmin)->assertStatus(200);
        $forMember = $this->lines(SearchGroup::Sessions, "spray {$word}", $member)->assertStatus(200);

        $details = array_column((array) $forAdmin->json('items'), 'detail', 'id');
        $this->assertEqualsCanonicalizing([$draft->public_id, $open->public_id], array_keys($details));
        $this->assertStringContainsString($area->name, (string) ($details[$draft->public_id]['text'] ?? ''), 'The admin is shown the place of an event for members.');
        $this->assertSame([$open->public_id], array_column((array) $forMember->json('items'), 'id'));
        foreach ([$forAdmin, $forMember] as $response) {
            foreach ((array) $response->json('items') as $line) {
                foreach (['state', 'private', 'onlineLink', 'createdAt', 'publishedAt', 'access', 'payArrangement', 'taxClasses', 'listings', 'mayTakeAttendance'] as $detail) {
                    $this->assertArrayNotHasKey($detail, (array) $line);
                }
            }
        }
    }

    public function test_an_event_over_is_left_out_for_a_member_and_past_for_an_admin_and_a_canceled_one_is_marked(): void
    {
        [, $member] = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $word = $this->word();
        $soon = $this->event("Lathe {$word} soon", start: $this->at(1));
        $later = $this->event("Lathe {$word} later", start: $this->at(5));
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$later->public_id.'/cancel', ['reason' => 'The lathe is away.'], $admin)->assertStatus(200);
        $this->drain();
        $this->travelTo($this->at(2));
        [, $admin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $forMember = $this->lines(SearchGroup::Sessions, $word, $member)->assertStatus(200);
        $forAdmin = $this->lines(SearchGroup::Sessions, $word, $admin)->assertStatus(200);

        $this->assertSame([$later->public_id], array_column((array) $forMember->json('items'), 'id'), 'What is over is left out.');
        $this->assertStringEndsWith(' · Canceled', (string) $forMember->json('items.0.detail.text'));
        $this->assertFalse($forMember->json('items.0.past'));
        $this->assertStringNotContainsString('away', (string) json_encode($forAdmin->json()), 'No reason is shown.');
        // Both match the words alike, so nothing fixes which comes first: the lines are compared by id.
        $past = array_column((array) $forAdmin->json('items'), 'past', 'id');
        $expected = [$soon->public_id => true, $later->public_id => true];
        ksort($past, SORT_STRING);
        ksort($expected, SORT_STRING);
        $this->assertSame($expected, $past, 'Both are past for an admin, and they are the only lines.');
    }

    public function test_a_change_through_the_api_and_a_change_of_its_area_leave_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $area = $this->ground->area();
        $category = $this->ground->category();
        $title = "Welding {$this->word()}";
        $program = $this->sessionFixture->eventProgram($title, [$category]);

        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->public_id.'/sessions', ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 21)), 'areas' => [['areaId' => $area->id]]], [...$admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $id = (string) $made->json('id');
        $this->drain();
        $this->assertHeldAsRebuilt(SearchGroup::Sessions, $id);
        $this->assertSame($title, $this->held(SearchGroup::Sessions, $id)?->fields['title'] ?? null);
        $renamed = "Bay {$this->word()}";
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$area->id, ['name' => $renamed], $admin)->assertStatus(200);
        $this->drain();

        $this->assertContains($renamed, (array) ($this->held(SearchGroup::Sessions, $id)?->fields['about'] ?? []), 'The event follows its area.');
        $this->assertHeldAsRebuilt(SearchGroup::Sessions, $id);
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $member] = $this->member();
        $few = $this->word();
        $many = $this->word();
        // A session's title is its program's, so the lines of a page are sessions of one program each.
        $fewProgram = $this->sessionFixture->eventProgram("Few {$few}", [$this->ground->category()], facts: ['registration' => SessionRegistration::None])->public_id;
        $manyProgram = $this->sessionFixture->eventProgram("Many {$many}", [$this->ground->category()], facts: ['registration' => SessionRegistration::None])->public_id;
        $yard = new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The yard');
        foreach (range(1, 2) as $n) {
            $this->sessionFixture->event("Few {$few}", [], $yard, $this->at($n), ['programId' => $fewProgram]);
        }
        foreach (range(1, 6) as $n) {
            $this->sessionFixture->event("Many {$many}", [], $yard, $this->at($n), ['programId' => $manyProgram]);
        }
        $this->drain();
        $this->lines(SearchGroup::Sessions, $few, $member)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Sessions, $few, $member)->assertStatus(200)->json('items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Sessions, $many, $member)->assertStatus(200)->json('items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
        [, $admin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->lines(SearchGroup::Sessions, $few, $admin)->assertStatus(200);
        [$adminFew, $adminFewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Sessions, $few, $admin)->assertStatus(200)->json('items'));
        [$adminMany, $adminManyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Sessions, $many, $admin)->assertStatus(200)->json('items'));
        $this->assertCount(2, $adminFewLines);
        $this->assertCount(6, $adminManyLines);
        $this->assertSame($adminFew, $adminMany, 'The admins\' lines cost the same too.');
    }

    /**
     * A member in good standing, signed in, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function member(): array
    {
        $holder = $this->people->person();
        $this->fixture->inGoodStanding(null, $holder);

        return $this->signedIn(person: $holder);
    }

    /**
     * A session made through the part, in a place of its own, published unless told otherwise.
     *
     * @param  string  $title  What it is called.
     * @param  array<string, mixed>  $facts  Other facts, as the sessions' fixture takes them.
     * @param  SessionPlaceInput|AreaPlace|null  $place  Where it is; somewhere else when null.
     * @param  ?\DateTimeImmutable  $start  When it starts; in three days when null.
     * @param  bool  $publish  Whether it is published.
     */
    private function event(string $title, array $facts = [], SessionPlaceInput|AreaPlace|null $place = null, ?\DateTimeImmutable $start = null, bool $publish = true): Session
    {
        return $this->sessionFixture->event($title, [$this->ground->category()], $place ?? new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The yard'), $start ?? $this->at(3), ['registration' => SessionRegistration::None, ...$facts], publish: $publish);
    }

    /**
     * A moment some whole days from now, at an hour of the day in UTC.
     *
     * @param  int  $days  How many days on.
     * @param  int  $hour  The hour, in UTC.
     */
    private function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return CarbonImmutable::now()->utc()->startOfDay()->addDays($days)->setTime($hour, 0)->toDateTimeImmutable();
    }

    /**
     * A moment as the API takes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
