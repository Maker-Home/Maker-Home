<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Services\Events\EventMetrics;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Services\Events\EventSeats;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\Registrations;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\SeatsTaken;
use App\Support\Metrics\MetricValue;
use App\Support\Registrations\RegistrationAsk;
use App\Support\Registrations\RegistrationsMade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Events\EventsTestCase;

/**
 * The metric of the seats filled this week (docs/design.md REP-1, REP-4, QUE-1, EVT-6, P6): of the
 * published events that limit their seats and first meet from Monday to Sunday, the seats taken, each held
 * to its limit, out of their limits. A week a few weeks on is read at a moment in it, so what a test makes
 * is all in the future; the run's database keeps what other tests left, so each figure is read before and
 * after what a test makes, and only the difference is held to.
 */
final class SeatsFilledMetricTest extends EventsTestCase
{
    public function test_an_event_counts_its_seats_taken_with_its_guests_out_of_its_limit(): void
    {
        $before = $this->filled();

        $event = $this->openEvent($this->monday()->modify('+1 day 18 hours'), 10);
        $person = $this->people->person();
        $made = $this->app->make(Registrations::class)->register(new RegistrationAsk($event, $person, [], $person, guestCount: 2));
        $this->assertInstanceOf(RegistrationsMade::class, $made);

        $after = $this->filled();
        $this->assertSame([3, 10], [$after->value - $before->value, (int) $after->total - (int) $before->total], 'One person and two guests, of ten seats.');
        $this->assertSame([$this->monday()->format('Y-m-d'), $this->monday()->modify('+6 days')->format('Y-m-d'), null, null, false], [$after->from, $after->until, $after->currency, $after->previousValue, $after->valueIsMore]);
    }

    public function test_an_event_with_no_limit_canceled_private_a_draft_or_first_meeting_outside_the_week_is_left_out(): void
    {
        $before = $this->filled();
        $monday = $this->monday();
        $category = $this->ground->category();

        $this->events->event('No limit', [$category], self::elsewhere(), $monday->modify('+1 day 18 hours'), $this->free());
        $canceled = $this->events->event('Canceled', [$category], self::elsewhere(), $monday->modify('+2 days 18 hours'), [...$this->free(), 'seats' => 8]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'A sample cancel.'));
        $this->events->event('Private', [$category], self::elsewhere(), $monday->modify('+3 days 18 hours'), [...$this->free(), 'seats' => 8, 'private' => true], publish: false);
        $this->events->event('Draft', [$category], self::elsewhere(), $monday->modify('+3 days 18 hours'), [...$this->free(), 'seats' => 8], publish: false);
        $this->events->event('Sunday before', [$category], self::elsewhere(), $monday->modify('-1 minute'), [...$this->free(), 'seats' => 8], minutes: 30);
        $this->events->event('Monday after', [$category], self::elsewhere(), $monday->modify('+7 days'), [...$this->free(), 'seats' => 8]);

        $after = $this->filled();
        $this->assertSame([0, 0], [$after->value - $before->value, (int) $after->total - (int) $before->total]);
    }

    public function test_a_limit_lowered_below_the_seats_taken_counts_as_full_and_never_more(): void
    {
        $event = $this->openEvent($this->monday()->modify('+4 days 18 hours'), 2);
        $before = $this->filled();
        $this->app->make(SeatsTaken::class)->add('sample', static fn (array $keys): array => in_array($event->id, $keys, true) ? [$event->id => 5] : [], 0);

        $after = $this->filled();

        $this->assertSame([2, 0], [$after->value - $before->value, (int) $after->total - (int) $before->total], 'Five taken of two seats counts as the two.');
    }

    public function test_a_class_is_read_with_its_courses_seats(): void
    {
        $before = $this->filled();
        $course = $this->ground->twoPriceCourse($this->money(100), $this->money(200), $this->money(0));

        $this->events->twoPriceClass($this->ground->area('Area '.bin2hex(random_bytes(4))), $this->ground->category(), $course, $this->monday()->modify('+2 days 18 hours'));

        $after = $this->filled();
        $this->assertSame([0, 12], [$after->value - $before->value, (int) $after->total - (int) $before->total], 'Its course\'s twelve seats.');
    }

    public function test_past_its_ceiling_the_value_says_it_is_more(): void
    {
        $this->openEvent($this->monday()->modify('+1 day 9 hours'), 4);
        $this->openEvent($this->monday()->modify('+1 day 12 hours'), 4);
        $source = new EventMetrics($this->app->make(EventRules::class), $this->app->make(EventSeats::class), $this->app->make(SeatsTaken::class), $this->app->make(MembershipDays::class), 1);

        $this->assertTrue($this->filled($source)->valueIsMore);
        $this->assertFalse($this->filled()->valueIsMore, 'Under the ceiling the value is whole.');
    }

    public function test_it_is_left_out_without_the_permission_to_view_every_event(): void
    {
        [, $both] = $this->signedIn([Permission::ReportsMetricView, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $metricsOnly] = $this->signedIn([Permission::ReportsMetricView]);
        $path = '/api/v1/metrics?key='.EventMetrics::SEATS_FILLED;

        $given = $this->callOperation('GET', $path, headers: $both)->assertStatus(200)->json('items');
        $this->assertSame([[EventMetrics::SEATS_FILLED, 'Seats filled', 'count']], array_map(static fn (array $item): array => [$item['key'], $item['name'], $item['unit']], (array) $given));
        $this->assertSame([], $this->callOperation('GET', $path, headers: $metricsOnly)->assertStatus(200)->json('items'));
    }

    public function test_a_reading_runs_no_more_statements_than_the_source_states(): void
    {
        $category = $this->ground->category();
        $this->openEvent($this->monday()->modify('+1 day 18 hours'), 6);
        $this->events->event('Limited', [$category], self::elsewhere(), $this->monday()->modify('+5 days 10 hours'), [...$this->free(), 'seats' => 5]);
        $course = $this->ground->twoPriceCourse($this->money(100), $this->money(200), $this->money(0));
        $this->events->twoPriceClass($this->ground->area('Area '.bin2hex(random_bytes(4))), $category, $course, $this->monday()->modify('+3 days 18 hours'));
        $source = $this->app->make(EventMetrics::class);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $this->filled($source);

        $this->assertGreaterThan(0, $statements);
        $this->assertLessThanOrEqual($source->statements(), $statements);

        $stated = $source->statements();
        $this->app->make(SeatsTaken::class)->add('counted', static function (array $keys): array {
            DB::table('events')->whereIn('id', $keys)->count();

            return [];
        }, 1);
        $statements = 0;
        $this->filled($source);
        $this->assertSame($stated + 1, $source->statements(), 'A counter added states its own statements.');
        $this->assertLessThanOrEqual($source->statements(), $statements);
    }

    /**
     * The Monday, at its first moment in UTC, the organization's time zone here, of the week three weeks on.
     */
    private function monday(): \DateTimeImmutable
    {
        return CarbonImmutable::now()->utc()->startOfWeek()->addWeeks(3)->toDateTimeImmutable();
    }

    /**
     * The metric as it is worked out on the Wednesday of that week.
     *
     * @param  ?EventMetrics  $source  The source; the catalogue's when null.
     */
    private function filled(?EventMetrics $source = null): MetricValue
    {
        $values = ($source ?? $this->app->make(EventMetrics::class))->read([EventMetrics::SEATS_FILLED], $this->monday()->modify('+2 days 12 hours'));
        $this->assertCount(1, $values);

        return $values[0];
    }

    /**
     * The prices of an event that costs nothing, as the fixture takes them.
     *
     * @return array<string, mixed>
     */
    private function free(): array
    {
        return ['prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)];
    }

    /**
     * A published event for everyone, free and asking no agreement, that takes two guests on each registration.
     *
     * @param  \DateTimeImmutable  $start  Its one meeting's start.
     * @param  int  $seats  Its seats.
     */
    private function openEvent(\DateTimeImmutable $start, int $seats): Event
    {
        $book = $this->app->make(EventRepository::class);
        $event = $book->create(new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked', 'guestLimit'],
            title: 'Sample open night',
            categoryIds: [$this->ground->category()->id],
            audience: EventAudience::Everyone,
            seats: $seats,
            agreementsAsked: false,
            ageLines: [],
            guestLimit: 2,
        ), null, self::elsewhere(), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }
}
