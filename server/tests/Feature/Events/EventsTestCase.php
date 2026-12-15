<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Http\Requests\Calendar\ListAreaBusyTimesRequest;
use App\Http\Requests\Calendar\ListEventsRequest;
use App\Http\Requests\Events\CancelEventRequest;
use App\Http\Requests\Events\ChangeEventRequest;
use App\Http\Requests\Events\CreateEventRequest;
use App\Http\Requests\Events\ReadEventNeighborsRequest;
use App\Http\Requests\Events\RepeatEventRequest;
use App\Http\Requests\Events\ScheduleClassRequest;
use App\Http\Requests\Events\SetEventInstructorsRequest;
use App\Http\Requests\Events\SetEventLinksRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Events\EventPlaceInput;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Events\SetUpForEvents;

/**
 * The base of the events part's integration and operation tests, on the memberships part's base: a person
 * acting, hooks recorded, every setting at its default as values a test can change, real callers and the
 * real permission function over real roles, standing and sets of people. The areas, categories and
 * courses an event names are made through {@see SetUpForEvents} alone.
 */
abstract class EventsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the two tags binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateEventRequest::class, ChangeEventRequest::class, SetEventInstructorsRequest::class, SetEventLinksRequest::class, CancelEventRequest::class, RepeatEventRequest::class, ScheduleClassRequest::class, ListEventsRequest::class, ListAreaBusyTimesRequest::class, ReadEventNeighborsRequest::class];

    protected SetUpForEvents $ground;

    protected EventFixture $events;

    /** The day the test started, at its start in UTC. */
    protected CarbonImmutable $today;

    #[\Override]
    protected function setUp(): void
    {
        // The clock stands at noon UTC of the day the test starts, before anything is made, so that a run
        // that crosses midnight makes its days from one day alone.
        $this->today = CarbonImmutable::now()->utc()->startOfDay();
        $this->travelTo($this->today->setTime(12, 0));
        parent::setUp();
        $this->ground = $this->app->make(SetUpForEvents::class);
        $this->events = $this->app->make(EventFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the two tags' form requests after it.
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
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An admin who runs events, holding every permission of Events, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function admin(): array
    {
        return $this->signedIn(self::everyPermissionOf([Area::Events]));
    }

    /**
     * Put some people on the list of instructors of a class's course, as the courses part adds them,
     * so they may be named on its classes (CERT-11).
     *
     * @param  Event  $event  The class; an event with no course is left as it is.
     * @param  list<Person>  $people  Who is added.
     */
    protected function onCourseList(Event $event, array $people): void
    {
        $course = $event->course_id === null ? null : $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail();
        if ($course === null) {
            return;
        }
        foreach ($people as $person) {
            $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        }
    }

    /**
     * A person signed in with a membership of a standing, and the header that names them.
     *
     * @param  \Closure(): Membership  $membership  Makes the membership, held by the person.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function memberSignedIn(\Closure $membership): array
    {
        $made = $membership();
        $holder = $this->stored(Person::class)->whereKey($made->person_id)->firstOrFail();

        return $this->signedIn(person: $holder);
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    protected function money(int $amount): Money
    {
        return $this->events->money($amount);
    }

    /**
     * A moment some whole days from the clock's day, at an hour of the day in UTC. The clock stands still
     * from setUp on, so the day moves only where the test travels.
     *
     * @param  int  $days  How many days on.
     * @param  int  $hour  The hour, in UTC.
     */
    protected function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return CarbonImmutable::now()->utc()->startOfDay()->addDays($days)->setTime($hour, 0)->toDateTimeImmutable();
    }

    /**
     * The start and the end a new event is made with in a body: some whole days on, from six in the evening to
     * eight, in UTC.
     *
     * @param  int  $days  How many days on.
     * @return array{startsAt: string, endsAt: string}
     */
    protected function timesBody(int $days = 3): array
    {
        return ['startsAt' => self::iso($this->at($days)), 'endsAt' => self::iso($this->at($days, 20))];
    }

    /**
     * A moment as the API takes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    protected static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The ids of the events a call of the calendar answers, every page followed.
     *
     * @param  string  $query  The query, without a cursor.
     * @param  array<string, string>  $headers  Headers to send.
     * @return list<string>
     */
    protected function listed(string $query, array $headers = []): array
    {
        return array_map(static fn (array $item): string => (string) $item['id'], $this->calendarItems($query, $headers));
    }

    /**
     * The whole items a call of the calendar answers, every page followed, so that a test finds its own
     * event however many other tests' events share the span.
     *
     * @param  string  $query  The query, without a cursor.
     * @param  array<string, string>  $headers  Headers to send.
     * @return list<array<string, mixed>>
     */
    protected function calendarItems(string $query, array $headers = []): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $items[] = (array) $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * The calendar's query for a span of days around now and one category.
     *
     * @param  string  $categoryId  The category.
     * @param  int  $fromDays  The first day, in days from today.
     * @param  int  $untilDays  The last day, in days from today.
     */
    protected function span(string $categoryId, int $fromDays = -1, int $untilDays = 60): string
    {
        $today = CarbonImmutable::now()->utc();

        return 'from='.$today->addDays($fromDays)->format('Y-m-d').'&until='.$today->addDays($untilDays)->format('Y-m-d').'&categoryId='.$categoryId;
    }

    /**
     * The hooks of the area events announced so far, each with what it is about and the fields it says
     * changed.
     *
     * @return list<array{HookName, array<string, string|int|bool|null>, list<string>}>
     */
    protected function eventHooks(): array
    {
        return array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0]->area() === HookArea::Events));
    }

    /**
     * A place elsewhere, which holds no area.
     */
    protected static function elsewhere(): EventPlaceInput
    {
        return new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot');
    }

    /**
     * The stored record of an event, read again.
     *
     * @param  Event  $event  The event.
     */
    protected function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->firstOrFail();
    }
}
