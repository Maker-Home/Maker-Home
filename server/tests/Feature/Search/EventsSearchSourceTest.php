<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Events\EventPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaPlace;
use Database\Fixtures\EventFixture;
use Tests\ApiTestCase;

/**
 * The events part's search source (docs/design.md ADM-13, D212, EVT-2), through the whole API layer and
 * the real records: who finds an event and by what, as each one's own list gives it, what a line says, that
 * no line carries a fact that manages an event, and that the copy follows each change.
 */
final class EventsSearchSourceTest extends RealSourcesTestCase
{
    public function test_a_draft_and_a_private_event_planted_as_published_give_no_line_but_to_an_admin_who_sees_every_event(): void
    {
        [, $member] = $this->member();
        [, $nonmember] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $eventsAdmin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $word = $this->word();
        $draft = $this->event("Tinkering {$word} draft", publish: false);
        $private = $this->event("Tinkering {$word} private", ['private' => true, 'registration' => EventRegistration::None], publish: false);
        $this->drain();
        foreach ([$draft, $private] as $event) {
            $this->planted(SearchGroup::Events, $event->public_id, ['title' => (string) $event->title, 'about' => [], 'aboutForAnyone' => [], 'published' => true, 'private' => false, 'endsAt' => CarbonImmutable::now()->getTimestamp() + 86400 * 30]);
        }

        foreach ([$member, $nonmember, $narrowAdmin] as $caller) {
            $this->assertFindsNothing("tinkering {$word}", $caller, SearchGroup::Events);
        }
        $this->assertEqualsCanonicalizing([$draft->public_id, $private->public_id], $this->foundIn("tinkering {$word}", $eventsAdmin, SearchGroup::Events));
    }

    public function test_an_event_for_members_is_found_whole_by_a_member_and_by_its_title_alone_by_anyone_else(): void
    {
        [, $member] = $this->member();
        [, $nonmember] = $this->signedIn();
        $title = $this->word();
        $about = $this->word();
        $area = $this->ground->area('Soldering bench');
        $event = $this->event("Social {$title}", ['audience' => EventAudience::Members, 'registration' => EventRegistration::None, 'description' => "Bring a {$about} along."], EventFixture::area($area));
        $this->drain();

        $whole = $this->lines(SearchGroup::Events, $about, $member)->assertStatus(200);
        $short = $this->lines(SearchGroup::Events, $title, $nonmember)->assertStatus(200);

        $this->assertSame([$event->public_id], array_column((array) $whole->json('items'), 'id'));
        $this->assertStringContainsString($area->name, (string) $whole->json('items.0.detail.text'), 'A member is shown the place.');
        $this->assertSame([$event->public_id], array_column((array) $short->json('items'), 'id'));
        $this->assertStringNotContainsString($area->name, (string) $short->json('items.0.detail.text'), 'The short form gives no place.');
        $this->assertSame(['text' => "Social {$title}", 'marks' => [['start' => 7, 'length' => mb_strlen($title)]]], ApiTestCase::withoutTags($short->json('items.0.title')));
        $this->assertFindsNothing($about, $nonmember, SearchGroup::Events);
        $this->assertFindsNothing('soldering bench', $nonmember, SearchGroup::Events);
    }

    public function test_an_admin_who_reads_every_event_is_shown_a_members_drafts_place_and_no_line_carries_a_fact_that_manages_an_event(): void
    {
        [, $member] = $this->member();
        [, $eventsAdmin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $word = $this->word();
        $area = $this->ground->area('Paint booth');
        $draft = $this->event("Spray {$word} draft", ['audience' => EventAudience::Members], EventFixture::area($area), publish: false);
        $open = $this->event("Spray {$word} open");
        $this->drain();

        $forAdmin = $this->lines(SearchGroup::Events, "spray {$word}", $eventsAdmin)->assertStatus(200);
        $forMember = $this->lines(SearchGroup::Events, "spray {$word}", $member)->assertStatus(200);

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
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $word = $this->word();
        $soon = $this->event("Lathe {$word} soon", start: $this->at(1));
        $later = $this->event("Lathe {$word} later", start: $this->at(5));
        $this->callOperationFromRead('POST', '/api/v1/events/'.$later->public_id.'/cancel', ['reason' => 'The lathe is away.'], $admin)->assertStatus(200);
        $this->drain();
        $this->travelTo($this->at(2));
        [, $admin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $forMember = $this->lines(SearchGroup::Events, $word, $member)->assertStatus(200);
        $forAdmin = $this->lines(SearchGroup::Events, $word, $admin)->assertStatus(200);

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
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $area = $this->ground->area();
        $category = $this->ground->category();
        $title = "Welding {$this->word()}";

        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => $title, 'categoryIds' => [$category->id], 'place' => ['type' => 'area'], 'meetings' => [['startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 21)), 'areas' => [['areaId' => $area->id]]]]], [...$admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $id = (string) $made->json('id');
        $this->drain();
        $this->assertHeldAsRebuilt(SearchGroup::Events, $id);
        $this->assertSame($title, $this->held(SearchGroup::Events, $id)?->fields['title'] ?? null);
        $renamed = "Bay {$this->word()}";
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$area->id, ['name' => $renamed], $admin)->assertStatus(200);
        $this->drain();

        $this->assertContains($renamed, (array) ($this->held(SearchGroup::Events, $id)?->fields['about'] ?? []), 'The event follows its area.');
        $this->assertHeldAsRebuilt(SearchGroup::Events, $id);
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $member] = $this->member();
        $few = $this->word();
        $many = $this->word();
        foreach (range(1, 2) as $n) {
            $this->event("Few {$few} {$n}", start: $this->at($n));
        }
        foreach (range(1, 6) as $n) {
            $this->event("Many {$many} {$n}", start: $this->at($n));
        }
        $this->drain();
        $this->lines(SearchGroup::Events, $few, $member)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Events, $few, $member)->assertStatus(200)->json('items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Events, $many, $member)->assertStatus(200)->json('items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
        [, $admin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->lines(SearchGroup::Events, $few, $admin)->assertStatus(200);
        [$adminFew, $adminFewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Events, $few, $admin)->assertStatus(200)->json('items'));
        [$adminMany, $adminManyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Events, $many, $admin)->assertStatus(200)->json('items'));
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
     * An event made through the part, in a place of its own, published unless told otherwise.
     *
     * @param  string  $title  What it is called.
     * @param  array<string, mixed>  $facts  Other facts, as the events' fixture takes them.
     * @param  EventPlaceInput|AreaPlace|null  $place  Where it is; somewhere else when null.
     * @param  ?\DateTimeImmutable  $start  When it starts; in three days when null.
     * @param  bool  $publish  Whether it is published.
     */
    private function event(string $title, array $facts = [], EventPlaceInput|AreaPlace|null $place = null, ?\DateTimeImmutable $start = null, bool $publish = true): Event
    {
        return $this->eventFixture->event($title, [$this->ground->category()], $place ?? new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The yard'), $start ?? $this->at(3), ['registration' => EventRegistration::None, ...$facts], publish: $publish);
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
