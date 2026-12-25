<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Sessions;

use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatSessionRequestRecurrence;
use App\ApiClient\Session;
use App\ApiClient\SessionPlace;
use App\ApiClient\SessionRange;
use App\ApiClient\SessionRecurrence;
use App\ApiClient\SessionState;
use App\ApiClient\WhoCanComeLine;
use App\Support\Admin\Sessions\SessionWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase as Answers;

/**
 * A session's words for its program's type, place, seats, recurrence, range, states, age lines and days, as a calendar
 * names them.
 */
final class SessionWordsTest extends TestCase
{
    public function test_a_session_says_its_programs_type(): void
    {
        $class = Session::fromArray(Answers::calendarEvent());
        $event = Session::fromArray(Answers::calendarEvent(['type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]));

        $this->assertSame('Class', SessionWords::type($class));
        $this->assertSame('Event', SessionWords::type($event));
    }

    public function test_a_place_is_its_areas_name_online_or_its_own_words(): void
    {
        $this->assertSame('Area one', SessionWords::place(SessionPlace::fromArray(['type' => 'area', 'area' => ['id' => 'AreaArea', 'etag' => '"r7fe6c41685e6648445e5bf051f1ced16"', 'name' => 'Area one'], 'address' => null, 'words' => null])));
        $this->assertSame('Online', SessionWords::place(SessionPlace::fromArray(['type' => 'online', 'area' => null, 'address' => null, 'words' => null])));
        $this->assertSame('The fair grounds', SessionWords::place(SessionPlace::fromArray(['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The fair grounds'])));
        $this->assertSame('No location yet', SessionWords::place(null));
    }

    public function test_seats_say_what_the_server_answered(): void
    {
        $this->assertSame('3 left of 8', SessionWords::seats(Session::fromArray(Answers::calendarEvent(['seats' => ['limit' => 8, 'left' => 3, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('Full, of 4', SessionWords::seats(Session::fromArray(Answers::calendarEvent(['seats' => ['limit' => 4, 'left' => 0, 'status' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('No seats: nobody registers here', SessionWords::seats(Session::fromArray(Answers::calendarEvent(['seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
    }

    /**
     * Each frequency with each end, as the usual calendars say them: `{until}` stands for an end day, and
     * `{untilWords}` and `{dayWords}` for the words of the end day and of the session's day, each worked out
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

        $this->assertSame($expected, SessionWords::recurrence(SessionRecurrence::fromArray($rule), $day));
    }

    public function test_an_end_day_in_another_year_says_its_year(): void
    {
        $day = (new \DateTimeImmutable('today'))->modify('first day of march');
        $until = $day->modify('+1 year');
        $rule = new RepeatSessionRequestRecurrence(RecurrenceFrequency::Weekly, 1, ['TU'], until: $until->format('Y-m-d'));

        $this->assertSame('Weekly on Tuesday, until '.$until->format('F j, Y'), SessionWords::recurrence($rule, $day));
        $this->assertSame('Annually', SessionWords::repeats(new RepeatSessionRequestRecurrence(RecurrenceFrequency::Yearly), null));
    }

    public function test_a_range_is_named_as_a_calendar_names_it(): void
    {
        $this->assertSame('This session', SessionWords::range(SessionRange::ThisSession));
        $this->assertSame('This and following sessions', SessionWords::range(SessionRange::ThisAndFollowing));
        $this->assertSame('All sessions', SessionWords::range(SessionRange::AllSessions));
    }

    public function test_states_age_lines_and_days_read_in_plain_words(): void
    {
        $this->assertSame('Private', SessionWords::state(SessionState::Private));
        $this->assertSame('Withdrawn later', SessionWords::state('withdrawnLater'));
        $this->assertSame('From 0 to 15: does not attend', SessionWords::ageLine(WhoCanComeLine::fromArray(['fromAge' => 0, 'untilAge' => 16, 'line' => 'notAtAll'])));
        $day = substr(Answers::at('+10 days'), 0, 10);
        $this->assertSame((new \DateTimeImmutable($day))->format('l j F Y'), SessionWords::day($day));
    }
}
