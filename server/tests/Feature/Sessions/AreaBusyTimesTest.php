<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Memberships\Membership;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SessionFixture;
use Tests\Support\Database\CountsStatements;

/**
 * The times areas are taken by private uses: each area a private session books is answered as that area and the times
 * of its part alone, the same to every caller, with nothing else of the session reaching any of them (EVT-25, EVT-26).
 */
final class AreaBusyTimesTest extends SessionsTestCase
{
    use CountsStatements;

    public function test_each_private_use_is_its_area_and_times_alone_the_same_to_every_caller_and_nothing_else_of_the_event_reaches_one(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category('Hidden category');
        $program = $this->ground->membersProgram($this->money(0));
        $host = $this->people->person(name: 'Pat Example');
        $private = $this->sessions->event('Secret birthday party', [$category], SessionFixture::area($area), $this->at(3), ['private' => true, 'registration' => SessionRegistration::None, 'description' => 'Cake on the long bench.'], minutes: 180, publish: false, instructors: [$host]);
        $later = $this->sessions->event('Secret workshop', [$category], SessionFixture::area($area), $this->at(10), ['private' => true, 'registration' => SessionRegistration::None], minutes: 180, publish: false);
        $session = $this->sessions->event('A class', [$category], SessionFixture::area($area), $this->at(4, 9), ['programId' => $program->id, 'private' => true], publish: false, instructors: [$host]);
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
        $this->assertSame([
            [$area->id, $area->name, self::iso($private->starts_at), self::iso($private->ends_at)],
            [$area->id, $area->name, self::iso($session->starts_at), self::iso($session->ends_at)],
            [$area->id, $area->name, self::iso($later->starts_at), self::iso($later->ends_at)],
        ], array_map(static fn (array $item): array => [$item['area']['id'], $item['area']['name'], $item['startsAt'], $item['endsAt']], $mine));
        $days = $this->app->make(SessionDays::class);
        foreach ($answer['items'] as $item) {
            $this->assertSame(['etag', 'area', 'startsAt', 'endsAt', 'day'], array_keys($item));
            $this->assertSame(['id', 'etag', 'name'], array_keys($item['area']));
            $this->assertSame($days->dayOf(new \DateTimeImmutable($item['startsAt'])), $item['day']);
        }
        $body = (string) $bodies[0];
        $secrets = ['Secret birthday party', 'Secret workshop', 'Cake on the long bench.', $private->public_id, $session->public_id, $later->public_id, $category->name, $category->id, $program->name, $program->id, 'Pat Example', $host->public_id];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame([], $this->sessionHooks(), 'A private event announces nothing.');
    }

    public function test_a_page_of_four_busy_times_in_four_areas_costs_the_statements_of_one(): void
    {
        // Days far on, which few other tests' events reach.
        $category = $this->ground->category('Hidden category');
        $page = fn (): array => (array) $this->callOperation('GET', $this->busySpan(302, 311).'&limit=200')->assertStatus(200)->json('items');
        $used = fn (int $day): mixed => $this->sessions->event('Private use', [$category], SessionFixture::area($this->ground->area('Area '.$day)), $this->at($day), ['private' => true, 'registration' => SessionRegistration::None], minutes: 60, publish: false);
        $used(303);
        $before = count($page());
        $one = $this->statementCount($page);
        foreach ([304, 305, 306] as $day) {
            $used($day);
        }

        $this->assertCount($before + 3, $page(), 'Three uses more, each of an area of its own.');
        $this->assertSame($one, $this->statementCount($page));
    }

    public function test_each_area_an_event_books_is_its_own_block_for_its_part(): void
    {
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        $start = $this->at(3);
        $made = $this->app->make(SessionRepository::class)->create($this->eventProgram('Private use', [$this->ground->category()->id]), new SessionInput(['private'], private: true), null, new SessionPlaceInput(SessionPlaceType::Area),
            new SessionTimesInput($start, $start->modify('+3 hours'), [new BookedAreaInput($classroom->id, $start, $start->modify('+1 hour')), new BookedAreaInput($shop->id)]),
        );
        $this->assertInstanceOf(Session::class, $made);

        $items = (array) $this->callOperation('GET', $this->busySpan(2, 4).'&limit=200')->assertStatus(200)->json('items');

        $this->assertSame([[$classroom->id, self::iso($start), self::iso($start->modify('+1 hour'))]], array_map(static fn (array $item): array => [$item['area']['id'], $item['startsAt'], $item['endsAt']], $this->inArea($items, $classroom->id)), 'The classroom for its part.');
        $this->assertSame([[$shop->id, self::iso($start), self::iso($start->modify('+3 hours'))]], array_map(static fn (array $item): array => [$item['area']['id'], $item['startsAt'], $item['endsAt']], $this->inArea($items, $shop->id)), 'The shop for the whole event.');
    }

    public function test_a_canceled_private_event_a_published_event_a_draft_and_private_events_online_and_elsewhere_give_none(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $canceled = $this->sessions->privateBooking($area, $category, $this->at(2));
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$canceled->public_id.'/cancel', ['reason' => 'Called off.'], $admin)->assertStatus(200);
        $this->sessions->event('Open night', [$category], SessionFixture::area($area), $this->at(3), ['registration' => SessionRegistration::None]);
        $this->sessions->event('Draft', [$category], SessionFixture::area($area), $this->at(4), ['registration' => SessionRegistration::None], publish: false);
        $this->sessions->event('Private call', [$category], new SessionPlaceInput(SessionPlaceType::Online, onlineLink: 'https://meet.example.org/private'), $this->at(5), ['private' => true, 'registration' => SessionRegistration::None], publish: false);
        $this->sessions->event('Private picnic', [$category], self::elsewhere(), $this->at(6), ['private' => true, 'registration' => SessionRegistration::None], publish: false);

        $this->assertSame([], $this->busyIn($area->id, -1, 30));
    }

    public function test_the_span_is_of_its_days_and_held_to_92_days(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $before = $this->sessions->privateBooking($area, $category, $this->at(1));
        $inside = $this->sessions->privateBooking($area, $category, $this->at(3));
        $after = $this->sessions->privateBooking($area, $category, $this->at(5));

        $items = $this->busyIn($area->id, 2, 4);

        $this->assertSame([self::iso($inside->starts_at)], array_map(static fn (array $item): string => $item['startsAt'], $items), 'Neither the one before nor the one after: '.$before->public_id.', '.$after->public_id.'.');
        $today = CarbonImmutable::now()->utc();
        $this->callOperation('GET', '/api/v1/areaBusyTimes?from='.$today->format('Y-m-d').'&until='.$today->addDays(93)->format('Y-m-d'))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
    }

    public function test_the_cursor_walks_each_item_once(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $private = [
            $this->sessions->event('Private booking', [$category], SessionFixture::area($area), $this->at(3), ['private' => true, 'registration' => SessionRegistration::None], publish: false),
            $this->sessions->event('Private booking again', [$category], SessionFixture::area($area), $this->at(10), ['private' => true, 'registration' => SessionRegistration::None], publish: false),
        ];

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
        $this->assertSame(array_map(static fn (Session $one): string => self::iso($one->starts_at), $private), array_map(static fn (array $item): string => $item['startsAt'], $walked));
    }

    public function test_a_retired_areas_private_use_is_answered(): void
    {
        $area = $this->ground->area('Old shop');
        $this->sessions->privateBooking($area, $this->ground->category(), $this->at(3));
        $this->app->make(AreaFixture::class)->retireStillNamed($area);

        $this->assertSame([$area->name], array_map(static fn (array $item): string => $item['area']['name'], $this->busyIn($area->id, -1, 30)));
    }

    public function test_the_calendar_and_the_read_by_id_still_leave_the_private_event_out(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $private = $this->sessions->privateBooking($area, $category, $this->at(3));

        $this->assertCount(1, $this->busyIn($area->id, -1, 30));
        $this->assertSame([], $this->listed($this->span($category->id)));
        $this->assertNotContains($private->public_id, $this->listed('from='.CarbonImmutable::now()->utc()->subDay()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(30)->format('Y-m-d')));
        $this->callOperation('GET', '/api/v1/sessions/'.$private->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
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
     * An integration key that may read every session, and the header that carries it.
     *
     * @return array<string, string>
     */
    private function key(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsSessionView, Permission::EventsSessionPublisherView->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
