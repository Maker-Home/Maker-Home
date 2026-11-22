<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\HookName;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Support\EventGround\EventCategoryFacts;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * Repeating an event by a recurrence in the calendar standard's terms (docs/design.md EVT-15): each repeat
 * is an event of its own in the state of the one repeated, naming the first event of its run, at the same
 * time of day on the organization's calendar across a change of the clocks; daily, weekly on chosen
 * weekdays, monthly by date or by numbered weekday, and yearly, ending after a count or on a day; the rule
 * is kept on the run's first event and answered on every event of the run; the run is extended from its
 * last event alone, whose rule replaces the run's; a repeat makes at most 366 events; the run ends on the
 * day of its last event that is not canceled; one clash makes none of the repeats; and one key sent twice
 * makes one set.
 */
final class RepeatEventTest extends EventsTestCase
{
    public function test_a_weekly_repeat_across_a_change_of_the_clocks_keeps_the_time_of_day_and_each_names_the_first_of_its_run(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, $zone->getName());
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $change = self::nextChangeOfTheClocks($zone);
        $start = CarbonImmutable::instance($change)->setTimezone($zone)->subDays(8)->setTime(19, 0)->utc()->toDateTimeImmutable();
        $night = $this->events->event('Open night', [$category], self::elsewhere(), $start, ['registration' => EventRegistration::None], 180);
        $this->hooks->announced = [];

        $made = $this->repeat($night, ['frequency' => 'weekly', 'count' => 4], $as)->assertStatus(201);

        $this->assertCount(3, (array) $made->json('items'));
        $weekday = strtoupper(substr(CarbonImmutable::instance($start)->setTimezone($zone)->format('D'), 0, 2));
        foreach ((array) $made->json('items') as $index => $repeat) {
            $local = CarbonImmutable::parse($repeat['meetings'][0]['startsAt'])->setTimezone($zone);
            $this->assertSame('19:00', $local->format('H:i'), 'The time of day is kept where the organization is.');
            $this->assertSame(CarbonImmutable::instance($start)->setTimezone($zone)->addWeeks($index + 1)->format('Y-m-d'), $local->format('Y-m-d'));
            $this->assertSame($night->public_id, $repeat['firstOfRunId']);
            $this->assertSame('published', $repeat['state']);
            $this->assertSame(['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$weekday], 'byMonthDay' => [], 'count' => 4, 'until' => null], ApiTestCase::withoutTags($repeat['recurrence']), 'Every event of the run answers its rule.');
        }
        $this->assertNotSame(
            CarbonImmutable::parse((string) $made->json('items.0.meetings.0.startsAt'))->format('H:i'),
            CarbonImmutable::parse((string) $made->json('items.2.meetings.0.startsAt'))->format('H:i'),
            'In UTC the hour moves with the clocks, so no fixed number of seconds was added.',
        );
        $this->assertCount(3, array_filter($this->eventHooks(), static fn (array $hook): bool => $hook[0] === HookName::EventPublished));
        $last = CarbonImmutable::parse((string) $made->json('items.2.meetings.0.startsAt'))->setTimezone($zone)->format('Y-m-d');
        $this->callOperation('GET', '/api/v1/events/'.$night->public_id, headers: $as)->assertStatus(200)->assertJsonPath('runEndsOn', $last)->assertJsonPath('firstOfRunId', null)->assertJsonPath('recurrence.count', 4);
        $kept = (string) DB::table('events')->where('id', $night->id)->value('recurrence');
        $this->assertSame('DTSTART;TZID=America/New_York:'.CarbonImmutable::instance($start)->setTimezone($zone)->format('Ymd\THis')."\r\nRRULE:FREQ=WEEKLY;BYDAY={$weekday};COUNT=4", $kept, 'The rule is kept as the standard\'s text on the run\'s first event.');
        $this->assertSame(3, DB::table('events')->where('first_of_run_event_id', $night->id)->whereNull('recurrence')->count());
    }

    public function test_daily_and_weekly_on_chosen_days_make_the_days_the_rule_gives_and_an_end_day_makes_its_own_events(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $daily = $this->events->event('Run daily', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $weekly = $this->events->event('Run on two days', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $ending = $this->events->event('Run to a day', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $day = $this->localDay(...);
        $code = fn (int $days): string => strtoupper(substr(CarbonImmutable::instance($this->at($days))->setTimezone($this->zone())->format('D'), 0, 2));

        $this->assertSame([$day(3), $day(4)], $this->days($this->repeat($daily, ['frequency' => 'daily', 'count' => 3], $as)->assertStatus(201)));
        $this->assertSame([$day(4), $day(9), $day(11)], $this->days($this->repeat($weekly, ['frequency' => 'weekly', 'byDay' => [$code(4), $code(2)], 'count' => 4], $as)->assertStatus(201)));
        $made = $this->repeat($ending, ['frequency' => 'weekly', 'until' => $day(16)], $as)->assertStatus(201);
        $this->assertSame([$day(9), $day(16)], $this->days($made));
        $this->assertSame(['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$code(2)], 'byMonthDay' => [], 'count' => null, 'until' => $day(16)], ApiTestCase::withoutTags($made->json('items.0.recurrence')));
    }

    public function test_monthly_by_numbered_weekday_last_weekday_and_day_and_yearly_repeat_on_the_same_place_in_the_calendar(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $zone = $this->zone();
        $month = CarbonImmutable::now($zone)->subMonth()->startOfMonth();
        $second = $month->modify('second saturday of this month')->setTime(14, 0);
        $lastSaturday = $month->modify('last saturday of this month')->setTime(14, 0);
        $tenth = $month->setDay(10)->setTime(14, 0);
        $yearAgo = CarbonImmutable::now($zone)->subYear()->addDays(5)->setTime(14, 0);
        $draft = fn (string $title, CarbonImmutable $start): Event => $this->events->event($title, [$category], self::elsewhere(), $start->utc()->toDateTimeImmutable(), ['registration' => EventRegistration::None], publish: false);
        $local = static fn (array $made): CarbonImmutable => CarbonImmutable::parse($made['meetings'][0]['startsAt'])->setTimezone($zone);

        $made = (array) $this->repeat($draft('Run on the second', $second), ['frequency' => 'monthly', 'byDay' => ['2SA'], 'count' => 3], $as)->assertStatus(201)->json('items');
        foreach ($made as $index => $repeat) {
            $this->assertSame([CarbonImmutable::SATURDAY, 2], [$local($repeat)->dayOfWeek, intdiv($local($repeat)->day - 1, 7) + 1]);
            $this->assertSame($month->addMonths($index + 1)->format('Y-m'), $local($repeat)->format('Y-m'));
            $this->assertSame('draft', $repeat['state']);
        }
        $made = (array) $this->repeat($draft('Run on the last', $lastSaturday), ['frequency' => 'monthly', 'byDay' => ['-1SA'], 'count' => 2], $as)->assertStatus(201)->json('items');
        $this->assertSame(CarbonImmutable::SATURDAY, $local($made[0])->dayOfWeek);
        $this->assertGreaterThan($local($made[0])->daysInMonth - 7, $local($made[0])->day, 'It is the last Saturday of its month.');
        $made = (array) $this->repeat($draft('Run on the tenth', $tenth), ['frequency' => 'monthly', 'byMonthDay' => [10], 'count' => 2], $as)->assertStatus(201)->json('items');
        $this->assertSame($month->addMonth()->setDay(10)->format('Y-m-d'), $local($made[0])->format('Y-m-d'));
        $made = (array) $this->repeat($draft('Run each year', $yearAgo), ['frequency' => 'yearly', 'count' => 2], $as)->assertStatus(201)->json('items');
        $this->assertSame($yearAgo->addYear()->format('Y-m-d'), $local($made[0])->format('Y-m-d'));
        $this->assertSame('14:00', $local($made[0])->format('H:i'));
    }

    public function test_a_rule_that_does_not_fit_the_event_or_has_no_end_is_refused_on_its_field_and_makes_nothing(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $event = $this->events->event('Run refused', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $day = $this->localDay(...);
        $weekday = CarbonImmutable::instance($this->at(2))->setTimezone($this->zone());
        $other = strtoupper(substr($weekday->addDay()->format('D'), 0, 2));

        foreach ([
            'recurrence' => ['frequency' => 'weekly'],
            'recurrence.byDay' => ['frequency' => 'daily', 'byDay' => ['MO'], 'count' => 2],
            'recurrence.until' => ['frequency' => 'daily', 'count' => 2, 'until' => $day(9)],
        ] as $field => $recurrence) {
            $this->repeat($event, $recurrence, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->repeat($event, ['frequency' => 'weekly'], $as)->assertJsonPath('error.fields.recurrence', 'Say when it ends: after a number of events or on a day.');
        foreach ([
            'recurrence.byDay' => ['frequency' => 'weekly', 'byDay' => [$other], 'count' => 2],
            'recurrence.byMonthDay' => ['frequency' => 'monthly', 'byMonthDay' => [$weekday->day === 1 ? 2 : 1], 'count' => 2],
            'recurrence.until' => ['frequency' => 'daily', 'until' => $day(2)],
        ] as $field => $recurrence) {
            $this->repeat($event, $recurrence, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->repeat($event, ['frequency' => 'weekly', 'byDay' => [$other], 'count' => 2], $as)->assertJsonPath('error.fields', ['recurrence.byDay' => 'The days include the event\'s own day, '.$weekday->format('l').'.']);

        $this->repeat($event, ['frequency' => 'daily', 'until' => $day(2 + 367)], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['recurrence.until' => 'A repeat makes at most 366 events: end it sooner.']);
        $this->assertSame(0, DB::table('events')->where('first_of_run_event_id', $event->id)->count());
        $this->assertNull(DB::table('events')->where('id', $event->id)->value('recurrence'));
    }

    public function test_a_fifth_weekday_repeats_only_as_the_last(): void
    {
        [, $as] = $this->admin();
        $fifth = $this->fifthWeekday($this->ground->category());
        $start = CarbonImmutable::instance($this->meetingStart($fifth))->setTimezone($this->zone());
        $code = strtoupper(substr($start->format('D'), 0, 2));

        $this->repeat($fifth, ['frequency' => 'monthly', 'byDay' => ['5'.$code], 'count' => 2], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['recurrence.byDay.0']]]);
        $this->repeat($fifth, ['frequency' => 'monthly', 'byDay' => ['4'.$code], 'count' => 2], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['recurrence.byDay' => 'The day is the event\'s own: the last '.$start->format('l').' of the month.']);
    }

    public function test_only_the_last_event_of_a_run_is_repeated_and_its_rule_replaces_the_runs(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $first = $this->events->event('Run extended', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $made = (array) $this->repeat($first, ['frequency' => 'weekly', 'count' => 3], $as)->assertStatus(201)->json('items');

        $this->repeat($first, ['frequency' => 'weekly', 'count' => 2], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['recurrence' => 'This event has later events in its run. Repeat the last of them.']);
        $this->repeat($made[0]['id'], ['frequency' => 'weekly', 'count' => 2], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['recurrence']]]);
        $more = (array) $this->repeat($made[1]['id'], ['frequency' => 'daily', 'count' => 2], $as)->assertStatus(201)->json('items');

        $this->assertSame($first->public_id, $more[0]['firstOfRunId'], 'The repeats of the last event join its run.');
        $this->assertSame($this->localDay(17), $this->localDayOf((string) $more[0]['meetings'][0]['startsAt']));
        $this->assertSame(['frequency' => 'daily', 'interval' => 1, 'byDay' => [], 'byMonthDay' => [], 'count' => 2, 'until' => null], ApiTestCase::withoutTags($more[0]['recurrence']));
        $this->callOperation('GET', '/api/v1/events/'.$first->public_id, headers: $as)->assertJsonPath('recurrence.frequency', 'daily');
        $this->assertStringContainsString('DTSTART;TZID='.$this->zone()->getName().':'.CarbonImmutable::instance($this->at(16))->setTimezone($this->zone())->format('Ymd\THis'), (string) DB::table('events')->where('id', $first->id)->value('recurrence'), 'The new rule starts from the event repeated.');
        $this->assertSame([$this->localDay(9), $this->localDay(16)], array_map(fn (array $event): string => $this->localDayOf($event['meetings'][0]['startsAt']), $made), 'The events already made keep their dates.');
        $this->callOperation('GET', '/api/v1/events/'.$this->events->event('Alone and kept', [$category], self::elsewhere(), $this->at(2), publish: false)->public_id, headers: $as)->assertJsonPath('recurrence', null);
    }

    public function test_the_admins_list_filters_by_run_over_every_page(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $first = $this->events->event('Run listed', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None], publish: false);
        $made = (array) $this->repeat($first, ['frequency' => 'daily', 'count' => 4], $as)->assertStatus(201)->json('items');
        $this->events->event('Run not listed', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None], publish: false);

        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/managedEvents?limit=2&firstOfRunId='.$first->public_id.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) $item['event']['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertSame([$first->public_id, ...array_map(static fn (array $event): string => (string) $event['id'], $made)], $ids);
        $this->callOperation('GET', '/api/v1/managedEvents?firstOfRunId='.$this->unknownId()->value, headers: $as)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_one_clash_makes_none_of_the_repeats_and_one_key_sent_twice_makes_one_set(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $night = $this->events->event('Weekly', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $this->events->event('In the way', [$category], EventFixture::area($area), $this->at(16, 19), ['registration' => EventRegistration::None]);
        $path = '/api/v1/events/'.$night->public_id.'/repeats';

        $this->repeat($night, ['frequency' => 'weekly', 'count' => 5], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['recurrence']]]);
        $this->assertSame(0, DB::table('events')->where('first_of_run_event_id', $night->id)->count());
        $this->assertNull(DB::table('events')->where('id', $night->id)->value('recurrence'));
        $this->callOperationFromRead('POST', $path, ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $key = [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value];
        $first = $this->callOperationFromRead('POST', $path, ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], $key)->assertStatus(201);
        $second = $this->callOperationFromRead('POST', $path, ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], $key)->assertStatus(201);

        $this->assertSame($first->json('items.0.id'), $second->json('items.0.id'));
        $this->assertSame(1, DB::table('events')->where('first_of_run_event_id', $night->id)->count());
    }

    public function test_the_run_ends_on_the_day_of_its_last_event_that_is_not_canceled_and_a_canceled_event_is_not_repeated(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $first = $this->events->event('Run', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None]);
        $made = (array) $this->repeat($first, ['frequency' => 'weekly', 'interval' => 2, 'count' => 3], $as)->assertStatus(201)->json('items');
        $this->assertSame($this->at(30)->format('Y-m-d'), $made[1]['runEndsOn']);
        $this->assertSame(2, $made[1]['recurrence']['interval']);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$made[1]['id'].'/cancellation', ['reason' => 'A holiday.'], $as)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$made[0]['id'], headers: $as)->assertJsonPath('runEndsOn', $this->at(16)->format('Y-m-d'))->assertJsonPath('firstOfRunId', $first->public_id);
        $this->repeat($made[1]['id'], ['frequency' => 'weekly', 'count' => 2], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->callOperation('GET', '/api/v1/events/'.$this->events->event('Alone', [$category], self::elsewhere(), $this->at(2), publish: false)->public_id, headers: $as)->assertJsonPath('runEndsOn', null);
    }

    /**
     * Repeat an event through the API, with a key of its own.
     *
     * @param  Event|string  $event  The event, or its id.
     * @param  array<string, mixed>  $recurrence  The recurrence sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function repeat(Event|string $event, array $recurrence, array $as): TestResponse
    {
        $id = $event instanceof Event ? $event->public_id : $event;

        return $this->callOperationFromRead('POST', '/api/v1/events/'.$id.'/repeats', ['recurrence' => $recurrence], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value]);
    }

    /**
     * The organization's time zone in the test.
     */
    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
    }

    /**
     * The day, where the organization is, of the moment {@see at()} gives so many days from today.
     *
     * @param  int  $days  Days from today.
     */
    private function localDay(int $days): string
    {
        return CarbonImmutable::instance($this->at($days))->setTimezone($this->zone())->format('Y-m-d');
    }

    /**
     * The day, where the organization is, of a moment as the API writes it.
     *
     * @param  string  $moment  The moment.
     */
    private function localDayOf(string $moment): string
    {
        return CarbonImmutable::parse($moment)->setTimezone($this->zone())->format('Y-m-d');
    }

    /**
     * The day of the first meeting of each event a repeat made, where the organization is.
     *
     * @param  TestResponse<Response>  $made  The repeat's answer.
     * @return list<string>
     */
    private function days(TestResponse $made): array
    {
        return array_map(fn (array $event): string => $this->localDayOf((string) $event['meetings'][0]['startsAt']), array_values((array) $made->json('items')));
    }

    /**
     * When an event's first meeting starts.
     *
     * @param  Event  $event  The event.
     */
    private function meetingStart(Event $event): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) DB::table('event_meetings')->where('event_id', $event->id)->min('starts_at'));
    }

    /**
     * The next moment the clocks change in a zone, within the coming year.
     *
     * @param  \DateTimeZone  $zone  The zone.
     */
    private static function nextChangeOfTheClocks(\DateTimeZone $zone): \DateTimeImmutable
    {
        $now = CarbonImmutable::now()->addDays(10)->getTimestamp();
        $transitions = $zone->getTransitions($now, $now + 366 * 86400);
        self::assertGreaterThan(1, count($transitions));

        return new \DateTimeImmutable('@'.$transitions[1]['ts']);
    }

    /**
     * A draft on the fifth such weekday of a month to come: the 29th of the first month that has one.
     *
     * @param  EventCategoryFacts  $category  Its category.
     */
    private function fifthWeekday(EventCategoryFacts $category): Event
    {
        $month = CarbonImmutable::now()->utc()->addMonth()->startOfMonth();
        while ($month->daysInMonth < 29) {
            $month = $month->addMonth();
        }

        return $this->events->event('Fifth', [$category], self::elsewhere(), $month->setDay(29)->setTime(14, 0)->toDateTimeImmutable(), ['registration' => EventRegistration::None], publish: false);
    }
}
