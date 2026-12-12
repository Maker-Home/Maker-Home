<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\HookName;
use App\Enums\Events\EventRegistration;
use App\Http\Resources\Events\EventRecurrence;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventsSettings;
use App\Support\Events\MeetingSpan;
use App\Support\Events\PlannedMeeting;
use App\Support\Events\RecurrenceRule;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaPlace;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A cancel or a move of this event, this and following events, or all events of a run (docs/design.md
 * EVT-15, EVT-8, EVT-25): which events each range reaches and which it leaves as they are, the run's
 * recurrence ended by a cancel past the event named and started again by a move of it, so that it gives the
 * days of the events from the one named on, a move its patterns cannot say refused, an event of no run, a
 * range too large and a move named from an event the range leaves refused, one check of the area for every
 * event moved, the time of day kept across a change of the clocks, and what each choice would change, said
 * before the press. The money and the messages of each event are its own hook's, held in the
 * registrations part's tests.
 *
 * The 401 events of a run too large take more than two seconds to make: that test is in the group `slow`.
 */
final class EventRangesTest extends EventsTestCase
{
    public function test_this_and_following_events_cancels_the_event_and_those_after_it_and_ends_the_rule_the_day_before_it(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)
            ->assertJsonPath('id', $run[1]->public_id)
            ->assertJsonPath('recurrence.count', null)
            ->assertJsonPath('recurrence.until', $this->dayBefore($run[1]));

        $this->assertSame([false, true, true, true], array_map(fn (Event $event): bool => $this->fresh($event)->canceled_at !== null, $run));
        $this->assertSame(array_map(static fn (Event $event): string => $event->public_id, array_slice($run, 1)), $this->announcedFor(HookName::EventCanceled));
    }

    public function test_all_events_leaves_an_event_started_and_one_canceled_and_ends_the_rule_before_the_first_not_started(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $this->travelTo($this->firstStart($run[0])->modify('+1 hour'));
        // Signed in again, after the time travelled.
        [, $as] = $this->admin();
        $this->hooks->announced = [];

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[3]->public_id.'/cancel', ['reason' => 'The season is over.', 'range' => 'allEvents'], $as)->assertStatus(200);

        $this->assertSame([false, true, true, true], array_map(fn (Event $event): bool => $this->fresh($event)->canceled_at !== null, $run));
        $this->assertSame('The room is closed.', $this->fresh($run[2])->cancel_reason, 'An event canceled already is left as it is.');
        $this->assertSame([$run[1]->public_id, $run[3]->public_id], $this->announcedFor(HookName::EventCanceled));
        $this->assertSame([null, $this->dayBefore($run[1])], $this->rule($run[0]));
    }

    public function test_a_cancel_of_this_event_leaves_the_rule_and_a_later_end_does_not_replace_an_earlier_one(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $kept = $this->fresh($run[0])->recurrence;

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'thisEvent'], $as)->assertStatus(200);
        $this->assertSame($kept, $this->fresh($run[0])->recurrence);
        $this->assertStringContainsString('COUNT=4', (string) $kept);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'thisAndFollowing'], $as)->assertStatus(200);
        $ended = $this->fresh($run[0])->recurrence;
        $this->assertSame([null, $this->dayBefore($run[2])], $this->rule($run[0]));

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[3]->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)->assertJsonPath('cancellation.reason', 'The room is closed.');
        $this->assertSame($ended, $this->fresh($run[0])->recurrence, 'The end the rule has is earlier, and kept.');
        $this->assertNull($this->fresh($run[0])->canceled_at);
    }

    public function test_an_event_of_no_run_is_refused_the_two_ranges_past_itself(): void
    {
        [, $as] = $this->admin();
        $event = $this->events->event('Range evening', [$this->ground->category()], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None]);
        $meeting = $this->meetings($event)[0];
        $move = ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($meeting->starts_at->addHour()), 'endsAt' => self::iso($meeting->ends_at->addHour())]], 'place' => ['type' => 'elsewhere', 'words' => 'The back yard'], 'reason' => 'The room is closed.'];

        foreach (['thisAndFollowing', 'allEvents'] as $range) {
            $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
            $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', [...$move, 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
        }
        $this->assertNull($this->fresh($event)->canceled_at);
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at));

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', [...$move, 'range' => 'thisEvent'], $as)->assertStatus(200);
    }

    public function test_a_move_of_this_and_following_events_moves_each_by_its_own_distance_and_starts_the_rule_again_from_it(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $days = $this->app->make(EventDays::class);
        $before = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $start = $before[1]->starts_at->toDateTimeImmutable()->modify('+1 day +1 hour');
        $this->hooks->announced = [];

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[1]->public_id.'/meetings', [
            'meetings' => [['id' => $before[1]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+90 minutes'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'thisAndFollowing',
        ], $as)->assertStatus(200)->assertJsonPath('move.reason', 'The room is being painted.');

        $after = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $this->assertTrue($after[0]->starts_at->equalTo($before[0]->starts_at), 'An event before the one named is left as it is.');
        $this->assertSame([self::iso($start), self::iso($start->modify('+90 minutes'))], [self::iso($after[1]->starts_at), self::iso($after[1]->ends_at)]);
        $seventh = $days->movedByDays($start, 7);
        $this->assertSame([$before[2]->public_id, self::iso($seventh), self::iso($days->movedByDays($start->modify('+90 minutes'), 7))], [$after[2]->public_id, self::iso($after[2]->starts_at), self::iso($after[2]->ends_at)], 'The next event keeps its meeting row, a week after the one named.');
        $this->assertSame(['The back yard', 'The room is being painted.'], [$this->fresh($run[2])->place_words, $this->fresh($run[2])->move_reason]);
        $this->assertSame([$run[1]->public_id, $run[2]->public_id], $this->announcedFor(HookName::EventChanged));
        $recurrence = RecurrenceRule::fromText((string) $this->fresh($run[0])->recurrence);
        $this->assertSame([[RecurrenceRule::WEEKDAYS[(int) $days->local($start)->format('N') - 1]], 2, $days->local($start)->format('Y-m-d H:i')], [$recurrence->byDay, $recurrence->count, $recurrence->start->format('Y-m-d H:i')], 'The rule counts the two events from the one named on.');
        $this->assertSame($this->firstDays(array_slice($run, 1)), $this->ruleDays($run[0]), 'The rule gives the days of the events from the one named on.');
    }

    public function test_a_move_of_all_events_named_from_an_event_that_has_started_is_refused_and_moves_nothing_sent_twice(): void
    {
        $run = $this->runOf(3);
        $before = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $kept = $this->fresh($run[0])->recurrence;
        $this->travelTo($before[0]->starts_at->toDateTimeImmutable()->modify('+1 minute'));
        // Signed in again, after the time travelled.
        [, $as] = $this->admin();
        $start = $before[0]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $path = '/api/v1/events/'.$run[0]->public_id.'/meetings';
        $body = [
            'meetings' => [['id' => $before[0]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'allEvents',
        ];
        $headers = $this->withTagOfWritten('PUT', $path, $body, $as);
        $this->hooks->announced = [];

        foreach ([1, 2] as $send) {
            $this->callOperation('PUT', $path, $body, $headers)->assertStatus(400)
                ->assertJsonPath('error.fields', ['range' => 'You can\'t move other events from this one: it has started or has people checked in. Move it alone, or choose the next event and This and following events.']);
        }

        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => self::iso($meeting->starts_at), $before), array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run), 'Nothing is moved.');
        $this->assertSame([], $this->announcedFor(HookName::EventChanged));
        $this->assertSame($kept, $this->fresh($run[0])->recurrence);
    }

    public function test_a_move_of_all_events_named_from_a_canceled_event_is_refused_as_one_event_is_and_moves_nothing(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $before = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $start = $before[1]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $this->hooks->announced = [];

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[1]->public_id.'/meetings', [
            'meetings' => [['id' => $before[1]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'allEvents',
        ], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');

        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => self::iso($meeting->starts_at), $before), array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run), 'Nothing is moved.');
        $this->assertSame([], $this->announcedFor(HookName::EventChanged));
    }

    public function test_after_a_move_of_a_run_ending_on_a_day_its_rule_gives_the_days_of_the_events_moved(): void
    {
        $start = $this->at(2);
        $days = $this->app->make(EventDays::class);
        $run = $this->runBy(['frequency' => 'weekly', 'until' => $days->dayOf($days->movedByDays($start, 14))], $start);
        $this->assertCount(3, $run);

        $this->moveFrom($run[0], 'allEvents', 2);

        $this->assertSame($this->firstDays($run), $this->ruleDays($run[0]));
    }

    public function test_after_a_move_of_a_run_on_two_weekdays_its_rule_gives_the_days_of_the_events_moved(): void
    {
        $start = $this->at(2);
        $days = $this->app->make(EventDays::class);
        $weekday = fn (\DateTimeImmutable $moment): string => RecurrenceRule::WEEKDAYS[(int) $days->local($moment)->format('N') - 1];
        $run = $this->runBy(['frequency' => 'weekly', 'byDay' => [$weekday($start), $weekday($start->modify('+2 days'))], 'count' => 4], $start);
        $this->assertCount(4, $run);

        $this->moveFrom($run[1], 'thisAndFollowing', 1);

        $this->assertSame($this->firstDays(array_slice($run, 1)), $this->ruleDays($run[0]));
        $this->assertSame(3, RecurrenceRule::fromText((string) $this->fresh($run[0])->recurrence)->count);
    }

    public function test_after_a_move_of_a_monthly_run_by_date_or_by_weekday_its_rule_gives_the_days_of_the_events_moved(): void
    {
        $days = $this->app->make(EventDays::class);
        // The tenth of next month: its weekday is the second of the month.
        $start = CarbonImmutable::now()->utc()->addMonthNoOverflow()->startOfMonth()->setDay(10)->setTime(16, 0)->toDateTimeImmutable();
        $local = $days->local($start);
        $byDate = $this->runBy(['frequency' => 'monthly', 'byMonthDay' => [(int) $local->format('j')], 'count' => 3], $start);
        $byWeekday = $this->runBy(['frequency' => 'monthly', 'byDay' => [(intdiv((int) $local->format('j') - 1, 7) + 1).RecurrenceRule::WEEKDAYS[(int) $local->format('N') - 1]], 'count' => 3], $start);

        $this->moveFrom($byDate[1], 'thisAndFollowing', 1);
        // A week on, each event is on the next such weekday of its month.
        $this->moveFrom($byWeekday[1], 'thisAndFollowing', 7);

        $this->assertSame($this->firstDays(array_slice($byDate, 1)), $this->ruleDays($byDate[0]));
        $this->assertSame($this->firstDays(array_slice($byWeekday, 1)), $this->ruleDays($byWeekday[0]));
    }

    public function test_a_move_of_a_range_named_from_an_event_moved_by_hand_moves_it_with_the_rest_and_leaves_it_off_the_rule(): void
    {
        $run = $this->runOf(4);
        // The second is moved alone a day on, off the weekday of the run.
        $this->moveFrom($run[1], 'thisEvent', 1);

        // Back on the run's weekday, the two after it move a day before theirs, the run's pattern with them.
        $this->moveFrom($run[1], 'thisAndFollowing', -1);

        $days = $this->firstDays(array_slice($run, 1));
        $this->assertSame($this->firstDays([$run[0]])[0], new \DateTimeImmutable($days[0], new \DateTimeZone('UTC'))->modify('-7 days')->format('Y-m-d'), 'The event named is back on the run\'s weekday.');
        $days[0] = new \DateTimeImmutable($days[0], new \DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
        $this->assertSame($days, $this->ruleDays($run[0]), 'The rule gives the pattern moved, the event moved by hand still a day off it.');
    }

    public function test_a_move_of_a_range_to_days_its_repeat_cannot_say_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->admin();
        $days = $this->app->make(EventDays::class);
        // A Monday, so that three days on is in the same week and seven days on in the next.
        $ahead = (8 - (int) $days->local($this->at(2))->format('N')) % 7;
        $start = $this->at(2 + $ahead);
        $run = $this->runBy(['frequency' => 'weekly', 'interval' => 2, 'byDay' => ['MO', 'FR'], 'count' => 4], $start);
        $before = array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run);
        $kept = $this->fresh($run[0])->recurrence;
        $meeting = $this->meetings($run[0])[0];
        $moved = $days->movedByDays($meeting->starts_at, 3);

        // Every other week on Thursday and Monday cannot say a Thursday and the Monday after it.
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', [
            'meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($moved), 'endsAt' => self::iso($moved->modify('+2 hours'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'allEvents',
        ], $as)->assertStatus(400)->assertJsonPath('error.fields', ['meetings' => 'You can\'t move these events together to that day: their repeat can\'t be kept on it. Choose another day, or move this event alone.']);

        $this->assertSame($before, array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run), 'Nothing is moved.');
        $this->assertSame($kept, $this->fresh($run[0])->recurrence);
    }

    public function test_after_a_move_of_all_events_from_the_last_or_from_the_middle_the_rule_gives_the_days_of_every_event_moved(): void
    {
        foreach ([2, 1] as $named) {
            $run = $this->runOf(3);

            $this->moveFrom($run[$named], 'allEvents', 1);

            $this->assertSame($this->firstDays($run), $this->ruleDays($run[0]));
            $this->assertSame(3, RecurrenceRule::fromText((string) $this->fresh($run[0])->recurrence)->count);
        }
    }

    public function test_after_a_move_of_this_and_following_events_then_of_all_events_the_rule_counts_from_its_own_start(): void
    {
        $run = $this->runOf(4);
        $this->moveFrom($run[2], 'thisAndFollowing', 1);

        $this->moveFrom($run[0], 'allEvents', 1);

        $this->assertSame($this->firstDays(array_slice($run, 2)), $this->ruleDays($run[0]), 'The rule still starts at the third event, and ends at the last.');
        $this->assertSame(2, RecurrenceRule::fromText((string) $this->fresh($run[0])->recurrence)->count);
    }

    public function test_a_move_of_all_events_that_changes_only_the_time_of_day_keeps_the_rule(): void
    {
        $run = $this->runOf(3);
        $kept = $this->fresh($run[0])->recurrence;

        $this->moveFrom($run[1], 'allEvents', 0, 1);

        $this->assertSame($kept, $this->fresh($run[0])->recurrence);
        $this->assertSame(self::iso($this->at(2)->modify('+1 hour')), self::iso($this->firstStart($run[0])));
    }

    public function test_after_a_move_of_a_range_with_an_event_moved_by_hand_its_rule_gives_the_pattern_s_day_in_that_one_s_place(): void
    {
        $run = $this->runOf(4);
        $this->moveFrom($run[2], 'thisEvent', 1);

        $this->moveFrom($run[1], 'thisAndFollowing', 2);

        // The event moved by hand keeps its own distance from the one named, a day past the run's weekday; the
        // rule gives the run's pattern, so in its place the day before it.
        $days = $this->firstDays(array_slice($run, 1));
        $days[1] = new \DateTimeImmutable($days[1], new \DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
        $this->assertSame($days, $this->ruleDays($run[0]));
    }

    public function test_a_move_of_all_events_across_a_change_of_the_clocks_keeps_the_time_of_day_where_the_organization_is(): void
    {
        [$zone, $change] = self::nearestChangeOfTheClocks();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, $zone->getName());
        $days = $this->app->make(EventDays::class);
        $start = CarbonImmutable::instance($change)->setTimezone($zone)->subDays(8)->setTime(19, 0)->utc()->toDateTimeImmutable();
        $run = $this->runBy(['frequency' => 'weekly', 'count' => 3], $start);

        $this->moveFrom($run[0], 'allEvents', 1, 1);

        $locals = array_map(fn (Event $event): string => $days->local($this->firstStart($event))->format('H:i'), $run);
        $this->assertSame(['20:00', '20:00', '20:00'], $locals, 'Each event is at the same time of day where the organization is, the clocks changed between them.');
        $this->assertSame([$days->dayOf($days->movedByDays($start, 1)), $days->dayOf($days->movedByDays($start, 8)), $days->dayOf($days->movedByDays($start, 15))], $this->firstDays($run));
        $this->assertNotSame($this->firstStart($run[0])->format('H:i'), $this->firstStart($run[2])->format('H:i'), 'The clocks changed between the first and the last.');
    }

    public function test_a_range_moved_into_a_clash_changes_nothing_and_one_moved_past_its_own_old_times_does_not_clash(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area('Range room');
        $place = EventFixture::areaById($area->id);
        $run = $this->runOf(5, $place);
        $before = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $other = $this->events->event('Range neighbor', [$this->ground->category()], $place, $before[3]->starts_at->toDateTimeImmutable()->modify('+1 day'), ['registration' => EventRegistration::None]);
        $move = fn (\DateTimeImmutable $start, string $range = 'allEvents', array $more = []): array => [
            'meetings' => [['id' => $before[0]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours')), 'areas' => [['areaId' => $area->id]]], ...$more],
            'place' => ['type' => 'area'],
            'reason' => 'The room is being painted.',
            'range' => $range,
        ];
        $first = $before[0]->starts_at->toDateTimeImmutable();

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move($first->modify('+1 day')), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonPath('error.fields.meetings', fn (string $words): bool => str_contains($words, 'Range neighbor'));
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move($first, more: [['startsAt' => self::iso($first->modify('+7 days')), 'endsAt' => self::iso($first->modify('+7 days +1 hour')), 'areas' => [['areaId' => $area->id]]]]), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonPath('error.fields.meetings', fn (string $words): bool => str_contains($words, 'Range night'));
        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => self::iso($meeting->starts_at), $before), array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run), 'Nothing is moved.');
        $this->assertSame([1, 1, 1, 1, 1], array_map(fn (Event $event): int => count($this->meetings($event)), $run));

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move($first->modify('+1 hour')), $as)->assertStatus(200);
        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => self::iso($meeting->starts_at->addHour()), $before), array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run));
        $this->assertNull($this->fresh($other)->canceled_at);
    }

    public function test_an_event_that_starts_between_the_read_and_the_press_is_left_and_the_rest_moved(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $path = '/api/v1/events/'.$run[2]->public_id.'/meetings';
        $read = $this->callOperation('GET', '/api/v1/events/'.$run[2]->public_id, headers: $as)->assertStatus(200)->assertJsonPath('ranges.allEvents', ['events' => 3, 'people' => 0]);
        $before = array_map(fn (Event $event): EventMeeting => $this->meetings($event)[0], $run);
        $start = $before[2]->starts_at->toDateTimeImmutable()->modify('+1 hour');
        $this->travelTo($before[0]->starts_at->toDateTimeImmutable()->modify('+1 minute'));
        // Signed in again, after the time travelled.
        [, $as] = $this->admin();

        $this->callOperation('PUT', $path, [
            'meetings' => [['id' => $before[2]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => 'allEvents',
        ], [...$as, 'If-Match' => (string) $read->json('etag')])->assertStatus(200);

        $this->assertSame([self::iso($before[0]->starts_at), self::iso($before[1]->starts_at->addHour()), self::iso($start)], array_map(fn (Event $event): string => self::iso($this->meetings($event)[0]->starts_at), $run), 'The event started since the read is left; the rest are moved.');
    }

    public function test_ranges_says_how_many_events_each_choice_changes_to_a_reader_of_every_event_alone(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[3]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $alone = $this->events->event('Range evening', [$this->ground->category()], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None]);
        [, $member] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/events/'.$run[1]->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges', ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 2, 'people' => 0], 'allEvents' => ['events' => 3, 'people' => 0]]);
        $this->callOperation('GET', '/api/v1/events/'.$run[3]->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges.thisEvent', ['events' => 0, 'people' => 0])->assertJsonPath('ranges.thisAndFollowing', ['events' => 0, 'people' => 0]);
        $this->callOperation('GET', '/api/v1/events/'.$alone->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges', ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => null, 'allEvents' => null]);
        $this->callOperation('GET', '/api/v1/events/'.$run[1]->public_id, headers: $member)->assertStatus(200)->assertJsonMissingPath('ranges');
    }

    public function test_a_cancel_and_a_move_of_a_range_cost_the_same_statements_for_each_event_more(): void
    {
        [, $as] = $this->admin();
        $costs = [];
        // A first act reads what later ones keep, so it is left out of the comparison.
        foreach ([2, 3, 4, 6] as $count) {
            $run = $this->runOf($count);
            $meeting = $this->meetings($run[0])[0];
            $moved = $this->statements(fn (): mixed => $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', [
                'meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($meeting->starts_at->addHour()), 'endsAt' => self::iso($meeting->ends_at->addHour())]],
                'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
                'reason' => 'The room is being painted.',
                'range' => 'allEvents',
            ], $as)->assertStatus(200));
            $canceled = $this->statements(fn (): mixed => $this->callOperationFromRead('POST', '/api/v1/events/'.$run[0]->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'allEvents'], $as)->assertStatus(200));
            $costs[$count] = [$canceled, $moved];
        }

        foreach ([0, 1] as $act) {
            $each = $costs[4][$act] - $costs[3][$act];
            $this->assertGreaterThan(0, $each);
            $this->assertSame(3 * $each, $costs[6][$act] - $costs[3][$act], 'Each event more costs the same statements: '.json_encode($costs));
        }
    }

    #[Group('slow')]
    public function test_a_range_of_more_than_400_events_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->admin();
        $first = $this->events->event('Range evening', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $book = $this->app->make(EventRepository::class);
        DB::transaction(function () use ($book, $first): void {
            $details = $book->getDetails($first);
            $access = $book->accessOf([$first])[$first->id];
            $place = EventRepository::storedPlace($first);
            $start = $this->at(2);
            for ($index = 1; $index <= 400; $index++) {
                $begins = $start->modify('+'.(15 * $index).' minutes');
                $book->make($details, $place, [new PlannedMeeting(new MeetingSpan($begins, $begins->modify('+10 minutes')))], $first->id, false, $access);
            }
        });

        $this->callOperationFromRead('POST', '/api/v1/events/'.$first->public_id.'/cancel', ['reason' => 'The room is closed.', 'range' => 'allEvents'], $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'That would change more than 400 events at once. Choose a later event and This and following events.']);

        $this->assertNull($this->fresh($first)->canceled_at);
        $this->assertSame(0, $this->stored(Event::class)->where('first_of_run_event_id', $first->id)->whereNotNull('canceled_at')->count());
    }

    public function test_a_move_of_a_run_with_no_end_that_has_stood_more_than_a_year_starts_the_rule_on_the_day_of_the_event_named(): void
    {
        $this->settings->set(EventsSettings::RECURRENCE_DAYS_AHEAD, EventsSettings::FEWEST_RECURRENCE_DAYS_AHEAD);
        $run = $this->runBy(['frequency' => 'daily'], $this->at(2));
        $first = $run[0];
        $book = $this->app->make(EventRepository::class);
        $later = [];
        DB::transaction(function () use ($book, $first, &$later): void {
            $details = $book->getDetails($first);
            $access = $book->accessOf([$first])[$first->id];
            $place = EventRepository::storedPlace($first);
            foreach ([400, 401, 402] as $day) {
                $begins = $this->at(2 + $day);
                $later[] = $book->make($details, $place, [new PlannedMeeting(new MeetingSpan($begins, $begins->modify('+2 hours')))], $first->id, true, $access);
            }
        });
        $this->travelTo($this->at(398));
        $days = $this->app->make(EventDays::class);
        $start = $this->firstStart($later[1])->modify('+1 day');

        $this->moveFrom($later[1], 'thisAndFollowing', 1);

        $this->assertSame($days->dayOf($start), RecurrenceRule::fromText((string) $this->fresh($first)->recurrence)->start->format('Y-m-d'), 'The rule starts again on the day the event named moved to, read past a year of days.');
        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$later[0]->public_id.'/cancel', ['reason' => 'The season is over.', 'range' => 'allEvents'], $as)->assertStatus(200);
    }

    /**
     * A run made by a repeat through the API, published, its first event first.
     *
     * @param  array<string, mixed>  $recurrence  The recurrence as the repeat takes it.
     * @param  \DateTimeImmutable  $start  When the first event starts.
     * @return list<Event>
     */
    private function runBy(array $recurrence, \DateTimeImmutable $start): array
    {
        [, $as] = $this->admin();
        $first = $this->events->event('Range night', [$this->ground->category()], self::elsewhere(), $start, ['registration' => EventRegistration::None]);
        $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeat', ['recurrence' => $recurrence], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [$this->fresh($first), ...$this->stored(Event::class)->where('first_of_run_event_id', $first->id)->orderBy('id')->get()->all()];
    }

    /**
     * Move an event's one meeting, with a range of its run, by whole days on the organization's calendar and
     * some hours, as an admin does, answered 200.
     *
     * @param  Event  $event  The event named.
     * @param  string  $range  The range.
     * @param  int  $days  How many days on.
     * @param  int  $hours  How many hours on, after the days.
     */
    private function moveFrom(Event $event, string $range, int $days, int $hours = 0): void
    {
        [, $as] = $this->admin();
        $meeting = $this->meetings($event)[0];
        $moved = $this->app->make(EventDays::class)->movedByDays($meeting->starts_at, $days)->modify("+{$hours} hours");
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', [
            'meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($moved), 'endsAt' => self::iso($moved->modify('+2 hours'))]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back yard'],
            'reason' => 'The room is being painted.',
            'range' => $range,
        ], $as)->assertStatus(200);
    }

    /**
     * The day each event's first meeting falls on where the organization is.
     *
     * @param  list<Event>  $events  The events.
     * @return list<string> Each `Y-m-d`.
     */
    private function firstDays(array $events): array
    {
        $days = $this->app->make(EventDays::class);

        return array_map(fn (Event $event): string => $days->dayOf($this->firstStart($event)), $events);
    }

    /**
     * Each day the rule a run's first event keeps gives.
     *
     * @param  Event  $first  The run's first event.
     * @return list<string> Each `Y-m-d`.
     */
    private function ruleDays(Event $first): array
    {
        return RecurrenceRule::occurrences(RecurrenceRule::fromText((string) $this->fresh($first)->recurrence));
    }

    /**
     * Of some zones, the one whose clocks change soonest after ten days on, and that moment: the run under
     * test is made as near now as a change of the clocks allows.
     *
     * @return array{0: \DateTimeZone, 1: \DateTimeImmutable}
     */
    private static function nearestChangeOfTheClocks(): array
    {
        $now = CarbonImmutable::now()->addDays(10)->getTimestamp();
        $nearest = null;
        foreach (['America/New_York', 'Europe/London', 'Australia/Sydney', 'America/Santiago', 'Pacific/Auckland'] as $name) {
            $zone = new \DateTimeZone($name);
            $transitions = $zone->getTransitions($now, $now + 366 * 86400);
            self::assertGreaterThan(1, count($transitions));
            if ($nearest === null || $transitions[1]['ts'] < $nearest[1]->getTimestamp()) {
                $nearest = [$zone, new \DateTimeImmutable('@'.$transitions[1]['ts'])];
            }
        }

        return $nearest;
    }

    /**
     * A run made by a weekly repeat through the API, published, from two days on, its first event first.
     *
     * @param  int  $count  How many events it holds, its first among them.
     * @param  ?EventPlaceInput  $place  Where it is; elsewhere when null.
     * @return list<Event>
     */
    private function runOf(int $count, EventPlaceInput|AreaPlace|null $place = null): array
    {
        [, $as] = $this->admin();
        $first = $this->events->event('Range night', [$this->ground->category()], $place ?? self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None]);
        $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [$this->fresh($first), ...$this->stored(Event::class)->where('first_of_run_event_id', $first->id)->orderBy('id')->get()->all()];
    }

    /**
     * An event's meetings as they are stored, the first first.
     *
     * @param  Event  $event  The event.
     * @return list<EventMeeting>
     */
    private function meetings(Event $event): array
    {
        return array_values($this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->get()->all());
    }

    /**
     * When an event's first meeting starts.
     *
     * @param  Event  $event  The event.
     */
    private function firstStart(Event $event): \DateTimeImmutable
    {
        return $this->meetings($event)[0]->starts_at->toDateTimeImmutable();
    }

    /**
     * The day before an event's first meeting, where the organization is.
     *
     * @param  Event  $event  The event.
     * @return string The day, `Y-m-d`.
     */
    private function dayBefore(Event $event): string
    {
        return new \DateTimeImmutable($this->app->make(EventDays::class)->dayOf($this->firstStart($event)), new \DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * The end of the rule a run's first event keeps: its count and its end day.
     *
     * @param  Event  $first  The run's first event.
     * @return array{0: ?int, 1: ?string}
     */
    private function rule(Event $first): array
    {
        $rule = EventRecurrence::ofText($this->fresh($first)->recurrence);
        $this->assertNotNull($rule);

        return [$rule->count, $rule->until];
    }

    /**
     * The events a hook was announced for since the record was emptied, in order.
     *
     * @param  HookName  $name  The hook.
     * @return list<string> Their public ids.
     */
    private function announcedFor(HookName $name): array
    {
        return array_values(array_map(static fn (array $hook): string => (string) $hook[1]['eventId'], array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === $name)));
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statements(\Closure $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }
}
