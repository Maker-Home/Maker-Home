<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarPlace;
use App\ApiClient\EventRange;
use App\ApiClient\EventRecurrence;
use App\ApiClient\EventState;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatEventRequestRecurrence;
use App\ApiClient\WhoCanComeLine;
use App\Support\Admin\Events\EventWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\Events\EventsScreenTestCase as Answers;

final class EventWordsTest extends TestCase
{
    public function test_a_class_names_its_course_and_a_series_its_meetings_and_never_calls_a_series_a_course(): void
    {
        $meeting = Answers::calendarEvent()['meetings'][0];
        $series = CalendarEvent::fromArray(Answers::calendarEvent(['meetings' => [$meeting, [...$meeting, 'id' => 'SecondSecondSecondSe01', 'etag' => '"r5272cac9b3f8b936d819830bb4c1ab85"']]]));
        $general = CalendarEvent::fromArray(Answers::calendarEvent(['type' => 'generalEvent', 'course' => null]));

        $this->assertSame('A class of Sample course, a series of 2 meetings', EventWords::type($series));
        $this->assertSame('A general event', EventWords::type($general));
    }

    public function test_a_place_is_its_areas_name_online_or_its_own_words(): void
    {
        $this->assertSame('Area one', EventWords::place(CalendarPlace::fromArray(['type' => 'area', 'area' => ['id' => 'AreaAreaAreaAreaArea01', 'etag' => '"r7fe6c41685e6648445e5bf051f1ced16"', 'name' => 'Area one'], 'address' => null, 'words' => null])));
        $this->assertSame('Online', EventWords::place(CalendarPlace::fromArray(['type' => 'online', 'area' => null, 'address' => null, 'words' => null])));
        $this->assertSame('The fair grounds', EventWords::place(CalendarPlace::fromArray(['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The fair grounds'])));
        $this->assertSame('No location yet', EventWords::place(null));
    }

    public function test_seats_say_what_the_server_answered(): void
    {
        $this->assertSame('3 left of 8', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => 8, 'left' => 3, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('Full, of 4', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => 4, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('No seats: nobody registers here', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
    }

    /**
     * Each frequency with each end, as the usual calendars say them: `{until}` stands for an end day, and
     * `{untilWords}` and `{dayWords}` for the words of the end day and of the event's day, each worked out
     * by the test.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function rules(): array
    {
        $rule = static fn (string $frequency, int $interval = 1, array $byDay = [], array $byMonthDay = [], ?int $count = null, ?string $until = null): array => ['frequency' => $frequency, 'interval' => $interval, 'byDay' => $byDay, 'byMonthDay' => $byMonthDay, 'count' => $count, 'until' => $until];

        return [
            'daily, never' => [$rule('daily'), 'Daily'],
            'every 3 days, a count' => [$rule('daily', 3, count: 10), 'Every 3 days, 10 times'],
            'weekly on one day, an end day' => [$rule('weekly', byDay: ['TU'], until: '{until}'), 'Weekly on Tuesday, until {untilWords}'],
            'every 2 weeks on two days' => [$rule('weekly', 2, ['WE', 'MO'], count: 4), 'Every 2 weeks on Monday, Wednesday, 4 times'],
            'every weekday' => [$rule('weekly', byDay: ['MO', 'TU', 'WE', 'TH', 'FR']), 'Every weekday (Monday to Friday)'],
            'weekly naming no day' => [$rule('weekly'), 'Weekly on {weekday}'],
            'monthly on a day' => [$rule('monthly', byMonthDay: [10], count: 12), 'Monthly on day 10, 12 times'],
            'monthly on a numbered weekday' => [$rule('monthly', byDay: ['2TU']), 'Monthly on the second Tuesday'],
            'monthly on the last weekday' => [$rule('monthly', byDay: ['-1FR'], until: '{until}'), 'Monthly on the last Friday, until {untilWords}'],
            'every 2 months' => [$rule('monthly', 2, byMonthDay: [1]), 'Every 2 months on day 1'],
            'annually' => [$rule('yearly'), 'Annually on {dayWords}'],
            'every 2 years, a count' => [$rule('yearly', 2, count: 5), 'Every 2 years on {dayWords}, 5 times'],
        ];
    }

    /**
     * @param  array<string, mixed>  $rule  The recurrence as the API answers it.
     * @param  string  $words  What it says.
     */
    #[DataProvider('rules')]
    public function test_a_recurrence_reads_as_the_usual_calendars_say_it(array $rule, string $words): void
    {
        $day = (new \DateTimeImmutable('today'))->modify('first day of march')->modify('+5 days');
        $until = $day->modify('+200 days');
        if (($rule['until'] ?? null) !== null) {
            $rule['until'] = $until->format('Y-m-d');
        }
        $expected = strtr($words, ['{untilWords}' => $until->format('F j'), '{dayWords}' => $day->format('F j'), '{weekday}' => $day->format('l')]);

        $this->assertSame($expected, EventWords::recurrence(EventRecurrence::fromArray($rule), $day));
    }

    public function test_an_end_day_in_another_year_says_its_year(): void
    {
        $day = (new \DateTimeImmutable('today'))->modify('first day of march');
        $until = $day->modify('+1 year');
        $rule = new RepeatEventRequestRecurrence(RecurrenceFrequency::Weekly, 1, ['TU'], until: $until->format('Y-m-d'));

        $this->assertSame('Weekly on Tuesday, until '.$until->format('F j, Y'), EventWords::recurrence($rule, $day));
        $this->assertSame('Annually', EventWords::repeats(new RepeatEventRequestRecurrence(RecurrenceFrequency::Yearly), null));
    }

    public function test_a_range_is_named_as_a_calendar_names_it(): void
    {
        $this->assertSame('This event', EventWords::range(EventRange::ThisEvent));
        $this->assertSame('This and following events', EventWords::range(EventRange::ThisAndFollowing));
        $this->assertSame('All events', EventWords::range(EventRange::AllEvents));
    }

    public function test_states_age_lines_and_days_read_in_plain_words(): void
    {
        $this->assertSame('Private', EventWords::state(EventState::Private));
        $this->assertSame('Withdrawn later', EventWords::state('withdrawnLater'));
        $this->assertSame('From 0 to 15: does not attend', EventWords::ageLine(WhoCanComeLine::fromArray(['fromAge' => 0, 'untilAge' => 16, 'line' => 'notAtAll'])));
        $day = substr(Answers::at('+10 days'), 0, 10);
        $this->assertSame((new \DateTimeImmutable($day))->format('l j F Y'), EventWords::day($day));
    }
}
