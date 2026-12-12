<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Memberships\Membership;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\EventFixture;

/**
 * The times areas are taken by private uses (docs/design.md EVT-25, EVT-26): each area a meeting of a
 * private event names is answered as that area and the times of its part, or of the meeting, alone, the same to every caller, and nothing
 * else of the event reaches any of them; a canceled private event, a published event, a draft, and a
 * private event online or elsewhere give none; the span is of the organization's days and is held to
 * 92 days; the cursor walks the list once; a retired area's private use is answered; and the calendar and
 * the read by id still leave the private event out.
 */
final class AreaBusyTimesTest extends EventsTestCase
{
    public function test_each_meeting_is_its_area_and_times_alone_the_same_to_every_caller_and_nothing_else_of_the_event_reaches_one(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category('Hidden category');
        $course = $this->ground->membersCourse($this->money(0));
        $host = $this->people->person(name: 'Pat Example');
        $private = $this->events->event('Secret birthday party', [$category], EventFixture::area($area), $this->at(3), ['private' => true, 'registration' => EventRegistration::None, 'description' => 'Cake on the long bench.'], minutes: 180, meetings: 2, publish: false, instructors: [$host]);
        $class = $this->events->event('A class', [$category], EventFixture::area($area), $this->at(4, 9), ['courseId' => $course->id, 'private' => true], publish: false, instructors: [$host]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $token] = $this->signedInWithPersonalToken();
        [, $admin] = $this->admin();
        $query = $this->busySpan(2, 11).'&limit=200';

        $bodies = [];
        foreach ([[], $member, $token, $this->key(), $admin] as $caller) {
            $read = $this->callOperation('GET', $query, headers: $caller)->assertStatus(200);
            $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $read->json()));
            $bodies[] = (string) json_encode($read->json('items'));
        }

        $this->assertCount(1, array_unique($bodies), 'Every caller is answered the same.');
        $answer = ['items' => json_decode($bodies[0], true)];
        $this->assertIsArray($answer['items']);
        $mine = $this->inArea($answer['items'], $area->id);
        $meetings = $this->meetingsOf($private);
        $this->assertSame([
            [$area->id, $area->name, self::iso($meetings[0]->starts_at), self::iso($meetings[0]->ends_at)],
            [$area->id, $area->name, self::iso($this->meetingsOf($class)[0]->starts_at), self::iso($this->meetingsOf($class)[0]->ends_at)],
            [$area->id, $area->name, self::iso($meetings[1]->starts_at), self::iso($meetings[1]->ends_at)],
        ], array_map(static fn (array $item): array => [$item['area']['id'], $item['area']['name'], $item['startsAt'], $item['endsAt']], $mine));
        $days = $this->app->make(EventDays::class);
        foreach ($answer['items'] as $item) {
            $this->assertSame(['etag', 'area', 'startsAt', 'endsAt', 'day'], array_keys($item));
            $this->assertSame(['id', 'etag', 'name'], array_keys($item['area']));
            $this->assertSame($days->dayOf(new \DateTimeImmutable($item['startsAt'])), $item['day']);
        }
        $body = (string) $bodies[0];
        $secrets = ['Secret birthday party', 'Cake on the long bench.', $private->public_id, $class->public_id, $category->name, $category->id, $course->name, $course->id, 'Pat Example', $host->public_id];
        foreach ([...$meetings, ...$this->meetingsOf($class)] as $meeting) {
            $secrets[] = $meeting->public_id;
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame([], $this->eventHooks(), 'A private event announces nothing.');
    }

    public function test_each_area_a_meeting_names_is_its_own_block_for_its_part(): void
    {
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        $start = $this->at(3);
        $made = $this->app->make(EventRepository::class)->create(new EventInput(['title', 'categoryIds', 'private', 'registration'], title: 'Private use', categoryIds: [$this->ground->category()->id], private: true, registration: EventRegistration::None), null, new EventPlaceInput(EventPlaceType::Area), [
            new MeetingInput(null, $start, $start->modify('+3 hours'), [new MeetingAreaInput($classroom->id, $start, $start->modify('+1 hour')), new MeetingAreaInput($shop->id)]),
        ]);
        $this->assertInstanceOf(Event::class, $made);

        $items = (array) $this->callOperation('GET', $this->busySpan(2, 4).'&limit=200')->assertStatus(200)->json('items');

        $this->assertSame([[$classroom->id, self::iso($start), self::iso($start->modify('+1 hour'))]], array_map(static fn (array $item): array => [$item['area']['id'], $item['startsAt'], $item['endsAt']], $this->inArea($items, $classroom->id)), 'The classroom for its part.');
        $this->assertSame([[$shop->id, self::iso($start), self::iso($start->modify('+3 hours'))]], array_map(static fn (array $item): array => [$item['area']['id'], $item['startsAt'], $item['endsAt']], $this->inArea($items, $shop->id)), 'The shop for the whole meeting.');
    }

    public function test_a_canceled_private_event_a_published_event_a_draft_and_private_events_online_and_elsewhere_give_none(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $canceled = $this->events->privateBooking($area, $category, $this->at(2));
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$canceled->public_id.'/cancel', ['reason' => 'Called off.'], $admin)->assertStatus(200);
        $this->events->event('Open night', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);
        $this->events->event('Draft', [$category], EventFixture::area($area), $this->at(4), ['registration' => EventRegistration::None], publish: false);
        $this->events->event('Private call', [$category], new EventPlaceInput(EventPlaceType::Online, onlineLink: 'https://meet.example.org/private'), $this->at(5), ['private' => true, 'registration' => EventRegistration::None], publish: false);
        $this->events->event('Private picnic', [$category], self::elsewhere(), $this->at(6), ['private' => true, 'registration' => EventRegistration::None], publish: false);

        $this->assertSame([], $this->busyIn($area->id, -1, 30));
    }

    public function test_the_span_is_of_its_days_and_held_to_92_days(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $before = $this->events->privateBooking($area, $category, $this->at(1));
        $inside = $this->events->privateBooking($area, $category, $this->at(3));
        $after = $this->events->privateBooking($area, $category, $this->at(5));

        $items = $this->busyIn($area->id, 2, 4);

        $this->assertSame([self::iso($this->meetingsOf($inside)[0]->starts_at)], array_map(static fn (array $item): string => $item['startsAt'], $items));
        $this->assertNotSame([], $this->meetingsOf($before));
        $this->assertNotSame([], $this->meetingsOf($after));
        $today = CarbonImmutable::now()->utc();
        $this->callOperation('GET', '/api/v1/areaBusyTimes?from='.$today->format('Y-m-d').'&until='.$today->addDays(93)->format('Y-m-d'))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
    }

    public function test_the_cursor_walks_each_item_once(): void
    {
        $area = $this->ground->area();
        $private = $this->events->event('Private booking', [$this->ground->category()], EventFixture::area($area), $this->at(3), ['private' => true, 'registration' => EventRegistration::None], meetings: 2, publish: false);

        $walked = [];
        $pages = 0;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $this->busySpan(2, 11).'&limit=1'.($cursor === null ? '' : '&cursor='.$cursor))->assertStatus(200);
            $this->assertLessThanOrEqual(1, count((array) $page->json('items')));
            $walked = [...$walked, ...$this->inArea((array) $page->json('items'), $area->id)];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor));

        $this->assertGreaterThanOrEqual(2, $pages);
        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => self::iso($meeting->starts_at), $this->meetingsOf($private)), array_map(static fn (array $item): string => $item['startsAt'], $walked));
    }

    public function test_a_retired_areas_private_use_is_answered(): void
    {
        $area = $this->ground->area('Old shop');
        $this->events->privateBooking($area, $this->ground->category(), $this->at(3));
        $this->app->make(AreaFixture::class)->retireStillNamed($area);

        $this->assertSame([$area->name], array_map(static fn (array $item): string => $item['area']['name'], $this->busyIn($area->id, -1, 30)));
    }

    public function test_the_calendar_and_the_read_by_id_still_leave_the_private_event_out(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $private = $this->events->privateBooking($area, $category, $this->at(3));

        $this->assertCount(1, $this->busyIn($area->id, -1, 30));
        $this->assertSame([], $this->listed($this->span($category->id)));
        $this->assertNotContains($private->public_id, $this->listed('from='.CarbonImmutable::now()->utc()->subDay()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(30)->format('Y-m-d')));
        $this->callOperation('GET', '/api/v1/events/'.$private->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * The path of the busy times for a span of days around now.
     *
     * @param  int  $fromDays  The first day, in days from today.
     * @param  int  $untilDays  The last day, in days from today.
     */
    private function busySpan(int $fromDays, int $untilDays): string
    {
        $today = CarbonImmutable::now()->utc();

        return '/api/v1/areaBusyTimes?from='.$today->addDays($fromDays)->format('Y-m-d').'&until='.$today->addDays($untilDays)->format('Y-m-d');
    }

    /**
     * The busy times of one area in a span of days around now, every page followed.
     *
     * @param  string  $areaId  The area.
     * @param  int  $fromDays  The first day, in days from today.
     * @param  int  $untilDays  The last day, in days from today.
     * @return list<array<string, mixed>>
     */
    private function busyIn(string $areaId, int $fromDays, int $untilDays): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $this->busySpan($fromDays, $untilDays).($cursor === null ? '' : '&cursor='.$cursor))->assertStatus(200);
            $items = [...$items, ...$this->inArea((array) $page->json('items'), $areaId)];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * The items of a page that name one area, since other tests of the run leave theirs.
     *
     * @param  array<mixed>  $items  The items.
     * @param  string  $areaId  The area.
     * @return list<array<string, mixed>>
     */
    private function inArea(array $items, string $areaId): array
    {
        $kept = [];
        foreach ($items as $item) {
            if (is_array($item) && is_array($item['area'] ?? null) && ($item['area']['id'] ?? null) === $areaId) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * An event's meetings, by their start.
     *
     * @param  Event  $event  The event.
     * @return list<EventMeeting>
     */
    private function meetingsOf(Event $event): array
    {
        return array_values($this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->get()->all());
    }

    /**
     * An integration key that may read every event, and the header that carries it.
     *
     * @return array<string, string>
     */
    private function key(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventView, Permission::EventsEventPublisherView->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
