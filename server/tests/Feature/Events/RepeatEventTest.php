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

/**
 * Repeating an event as one act (docs/design.md EVT-15; decision 10 of the plan): each repeat is an event
 * of its own in the state of the one repeated, naming the first event of its run, at the same time of day
 * on the organization's calendar across a change of the clocks; the second Saturday repeats as the second
 * Saturday and the last as the last, and a fifth weekday only as the last; the run ends on the day of its
 * last event that is not canceled; one clash makes none of the repeats; and one key sent twice makes one
 * set.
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

        $made = $this->callOperation('POST', '/api/v1/events/'.$night->public_id.'/repeats', ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 3], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        $this->assertCount(3, (array) $made->json('items'));
        foreach ((array) $made->json('items') as $index => $repeat) {
            $local = CarbonImmutable::parse($repeat['event']['meetings'][0]['startsAt'])->setTimezone($zone);
            $this->assertSame('19:00', $local->format('H:i'), 'The time of day is kept where the organization is.');
            $this->assertSame(CarbonImmutable::instance($start)->setTimezone($zone)->addWeeks($index + 1)->format('Y-m-d'), $local->format('Y-m-d'));
            $this->assertSame($night->public_id, $repeat['firstOfRunId']);
            $this->assertSame('published', $repeat['state']);
        }
        $this->assertNotSame(
            CarbonImmutable::parse((string) $made->json('items.0.event.meetings.0.startsAt'))->format('H:i'),
            CarbonImmutable::parse((string) $made->json('items.2.event.meetings.0.startsAt'))->format('H:i'),
            'In UTC the hour moves with the clocks, so no fixed number of seconds was added.',
        );
        $this->assertCount(3, array_filter($this->eventHooks(), static fn (array $hook): bool => $hook[0] === HookName::EventPublished));
        $last = CarbonImmutable::parse((string) $made->json('items.2.event.meetings.0.startsAt'))->setTimezone($zone)->format('Y-m-d');
        $this->callOperation('GET', '/api/v1/managedEvents/'.$night->public_id, headers: $as)->assertStatus(200)->assertJsonPath('runEndsOn', $last)->assertJsonPath('firstOfRunId', null);
    }

    public function test_the_second_saturday_repeats_as_the_second_saturday_the_last_as_the_last_and_a_fifth_only_as_the_last(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $month = CarbonImmutable::now()->utc()->addMonth()->startOfMonth();
        $second = $month->next(CarbonImmutable::SATURDAY)->addWeek();
        if ($month->dayOfWeek === CarbonImmutable::SATURDAY) {
            $second = $month->addWeek();
        }
        $workDay = $this->events->event('Work day', [$category], self::elsewhere(), $second->setTime(14, 0)->toDateTimeImmutable(), ['registration' => EventRegistration::None], publish: false);
        $last = $month->endOfMonth()->previous(CarbonImmutable::SATURDAY);
        if ($month->endOfMonth()->dayOfWeek === CarbonImmutable::SATURDAY) {
            $last = $month->endOfMonth()->startOfDay();
        }
        $lastDay = $this->events->event('Last Saturday', [$category], self::elsewhere(), $last->setTime(14, 0)->toDateTimeImmutable(), ['registration' => EventRegistration::None], publish: false);
        $repeat = fn (Event $event, string $pattern, int $times): array => (array) $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/repeats', ['pattern' => $pattern, 'times' => $times], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');

        foreach ($repeat($workDay, 'monthlySameWeekday', 4) as $index => $made) {
            $day = CarbonImmutable::parse($made['event']['meetings'][0]['startsAt']);
            $this->assertSame([CarbonImmutable::SATURDAY, 2], [$day->dayOfWeek, intdiv($day->day - 1, 7) + 1]);
            $this->assertSame($month->addMonths($index + 1)->format('Y-m'), $day->format('Y-m'));
            $this->assertSame('draft', $made['state']);
        }
        foreach ($repeat($lastDay, 'monthlyLastWeekday', 4) as $made) {
            $day = CarbonImmutable::parse($made['event']['meetings'][0]['startsAt']);
            $this->assertSame(CarbonImmutable::SATURDAY, $day->dayOfWeek);
            $this->assertGreaterThan($day->daysInMonth - 7, $day->day, 'It is the last Saturday of its month.');
        }
        $fifth = $this->fifthWeekday($category);
        $this->callOperation('POST', '/api/v1/events/'.$fifth->public_id.'/repeats', ['pattern' => 'monthlySameWeekday', 'times' => 2], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pattern']]]);
        $this->callOperation('POST', '/api/v1/events/'.$fifth->public_id.'/repeats', ['pattern' => 'monthlySameWeekday', 'weeks' => 1, 'times' => 2], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['weeks']]]);
    }

    public function test_one_clash_makes_none_of_the_repeats_and_one_key_sent_twice_makes_one_set(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $night = $this->events->event('Weekly', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $this->events->event('In the way', [$category], EventFixture::area($area), $this->at(16, 19), ['registration' => EventRegistration::None]);
        $path = '/api/v1/events/'.$night->public_id.'/repeats';

        $this->callOperation('POST', $path, ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 4], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['pattern']]]);
        $this->assertSame(0, DB::table('events')->where('first_of_run_event_id', $night->id)->count());
        $this->callOperation('POST', $path, ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 1], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $key = [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value];
        $first = $this->callOperation('POST', $path, ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 1], $key)->assertStatus(201);
        $second = $this->callOperation('POST', $path, ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 1], $key)->assertStatus(201);

        $this->assertSame($first->json('items.0.event.id'), $second->json('items.0.event.id'));
        $this->assertSame(1, DB::table('events')->where('first_of_run_event_id', $night->id)->count());
    }

    public function test_the_run_ends_on_the_day_of_its_last_event_that_is_not_canceled_and_a_canceled_event_is_not_repeated(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $first = $this->events->event('Run', [$category], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None]);
        $made = (array) $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeats', ['pattern' => 'everyWeeks', 'weeks' => 2, 'times' => 2], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->assertSame($this->at(30)->format('Y-m-d'), $made[1]['runEndsOn']);

        $this->callOperation('POST', '/api/v1/events/'.$made[1]['event']['id'].'/cancellation', ['reason' => 'A holiday.'], $as)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/managedEvents/'.$made[0]['event']['id'], headers: $as)->assertJsonPath('runEndsOn', $this->at(16)->format('Y-m-d'))->assertJsonPath('firstOfRunId', $first->public_id);
        $this->callOperation('POST', '/api/v1/events/'.$made[1]['event']['id'].'/repeats', ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 1], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->callOperation('GET', '/api/v1/managedEvents/'.$this->events->event('Alone', [$category], self::elsewhere(), $this->at(2), publish: false)->public_id, headers: $as)->assertJsonPath('runEndsOn', null);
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
