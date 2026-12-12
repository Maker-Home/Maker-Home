<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\RecurrenceFrequency;
use App\Support\Events\Recurrence;
use App\Support\Events\RecurrenceRule;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A recurrence's rule in the calendar standard's terms (docs/design.md EVT-15): the standard's own examples
 * of RFC 5545 section 3.8.5.3 that use only the parts the organization offers, from their start in New
 * York, the cases where readers of the rule are known to differ, the text it is kept as, and what the
 * organization does not offer.
 */
final class RecurrenceRuleTest extends TestCase
{
    /** The zone of the standard's examples. */
    private const string ZONE = 'America/New_York';

    /**
     * The standard's examples, and the cases where readers differ, each with every day it gives, its start first.
     *
     * @return array<string, array{0: Recurrence, 1: list<string>}>
     */
    public static function examples(): array
    {
        return [
            'daily for 10 occurrences' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 10), ['1997-09-02', '1997-09-03', '1997-09-04', '1997-09-05', '1997-09-06', '1997-09-07', '1997-09-08', '1997-09-09', '1997-09-10', '1997-09-11']],
            'daily until a day' => [self::rule('1997-12-20 09:00', RecurrenceFrequency::Daily, until: '1997-12-23'), ['1997-12-20', '1997-12-21', '1997-12-22', '1997-12-23']],
            'every 10 days, 5 occurrences' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, interval: 10, count: 5), ['1997-09-02', '1997-09-12', '1997-09-22', '1997-10-02', '1997-10-12']],
            'every other day' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, interval: 2, count: 4), ['1997-09-02', '1997-09-04', '1997-09-06', '1997-09-08']],
            'weekly for 10 occurrences' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], count: 10), ['1997-09-02', '1997-09-09', '1997-09-16', '1997-09-23', '1997-09-30', '1997-10-07', '1997-10-14', '1997-10-21', '1997-10-28', '1997-11-04']],
            'weekly until a day' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], until: '1997-12-23'), ['1997-09-02', '1997-09-09', '1997-09-16', '1997-09-23', '1997-09-30', '1997-10-07', '1997-10-14', '1997-10-21', '1997-10-28', '1997-11-04', '1997-11-11', '1997-11-18', '1997-11-25', '1997-12-02', '1997-12-09', '1997-12-16', '1997-12-23']],
            'weekly on Tuesday and Thursday for five weeks' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU', 'TH'], count: 10), ['1997-09-02', '1997-09-04', '1997-09-09', '1997-09-11', '1997-09-16', '1997-09-18', '1997-09-23', '1997-09-25', '1997-09-30', '1997-10-02']],
            'every other week' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, interval: 2, byDay: ['TU'], count: 4), ['1997-09-02', '1997-09-16', '1997-09-30', '1997-10-14']],
            'monthly on the first Friday for 10 occurrences' => [self::rule('1997-09-05 09:00', RecurrenceFrequency::Monthly, byDay: ['1FR'], count: 10), ['1997-09-05', '1997-10-03', '1997-11-07', '1997-12-05', '1998-01-02', '1998-02-06', '1998-03-06', '1998-04-03', '1998-05-01', '1998-06-05']],
            'monthly on the last Monday' => [self::rule('1997-09-29 09:00', RecurrenceFrequency::Monthly, byDay: ['-1MO'], count: 4), ['1997-09-29', '1997-10-27', '1997-11-24', '1997-12-29']],
            'every other month on the second Saturday' => [self::rule('1997-09-13 09:00', RecurrenceFrequency::Monthly, interval: 2, byDay: ['2SA'], count: 3), ['1997-09-13', '1997-11-08', '1998-01-10']],
            'monthly on the 31st, skipping the months that lack it' => [self::rule('1997-01-31 09:00', RecurrenceFrequency::Monthly, byMonthDay: [31], count: 5), ['1997-01-31', '1997-03-31', '1997-05-31', '1997-07-31', '1997-08-31']],
            'monthly on the 30th, skipping February' => [self::rule('1997-01-30 09:00', RecurrenceFrequency::Monthly, byMonthDay: [30], count: 3), ['1997-01-30', '1997-03-30', '1997-04-30']],
            'monthly on the 29th, kept in a leap February' => [self::rule('1996-01-29 09:00', RecurrenceFrequency::Monthly, byMonthDay: [29], count: 3), ['1996-01-29', '1996-02-29', '1996-03-29']],
            'every other month on a day' => [self::rule('1997-09-10 09:00', RecurrenceFrequency::Monthly, interval: 2, byMonthDay: [10], count: 3), ['1997-09-10', '1997-11-10', '1998-01-10']],
            'a fifth Wednesday repeated as the last, in months that lack a fifth' => [self::rule('1997-10-29 09:00', RecurrenceFrequency::Monthly, byDay: ['-1WE'], count: 3), ['1997-10-29', '1997-11-26', '1997-12-31']],
            'yearly from the 29th of February, skipping three years' => [self::rule('1996-02-29 09:00', RecurrenceFrequency::Yearly, count: 3), ['1996-02-29', '2000-02-29', '2004-02-29']],
            'every other year' => [self::rule('1997-06-10 09:00', RecurrenceFrequency::Yearly, interval: 2, count: 3), ['1997-06-10', '1999-06-10', '2001-06-10']],
            'daily across the change of clock in spring, at an hour that day lacks' => [self::rule('2026-03-07 02:30', RecurrenceFrequency::Daily, count: 3), ['2026-03-07', '2026-03-08', '2026-03-09']],
            'daily across the change of clock in autumn, at an hour that day has twice' => [self::rule('2026-10-31 01:30', RecurrenceFrequency::Daily, count: 3), ['2026-10-31', '2026-11-01', '2026-11-02']],
            'every other week on chosen weekdays across a year\'s end' => [self::rule('2026-12-21 18:00', RecurrenceFrequency::Weekly, interval: 2, byDay: ['MO', 'TH'], count: 6), ['2026-12-21', '2026-12-24', '2027-01-04', '2027-01-07', '2027-01-18', '2027-01-21']],
        ];
    }

    /**
     * @param  list<string>  $expected  Every day, its start first.
     */
    #[DataProvider('examples')]
    public function test_a_recurrence_gives_the_days_the_standard_gives(Recurrence $recurrence, array $expected): void
    {
        $this->assertSame(array_slice($expected, 1), RecurrenceRule::days($recurrence));
    }

    public function test_a_recurrence_is_kept_as_the_standards_text_and_read_back_whole(): void
    {
        $this->assertSame("DTSTART;TZID=America/New_York:19970902T090000\r\nRRULE:FREQ=DAILY;COUNT=10", RecurrenceRule::text(self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 10)));
        // The end day's last second where the organization is, in UTC.
        $this->assertSame("DTSTART;TZID=America/New_York:19970902T090000\r\nRRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=TU,TH;UNTIL=19971224T045959Z", RecurrenceRule::text(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, interval: 2, byDay: ['TH', 'TU'], until: '1997-12-23')));
        $this->assertSame("DTSTART;TZID=America/New_York:19970929T090000\r\nRRULE:FREQ=MONTHLY;BYDAY=-1MO;COUNT=4", RecurrenceRule::text(self::rule('1997-09-29 09:00', RecurrenceFrequency::Monthly, byDay: ['-1MO'], count: 4)));
        $this->assertSame("DTSTART;TZID=America/New_York:19970131T090000\r\nRRULE:FREQ=MONTHLY;BYMONTHDAY=31;COUNT=5", RecurrenceRule::text(self::rule('1997-01-31 09:00', RecurrenceFrequency::Monthly, byMonthDay: [31], count: 5)));
        $this->assertSame("DTSTART;TZID=America/New_York:19960229T090000\r\nRRULE:FREQ=YEARLY;INTERVAL=3;UNTIL=20050101T045959Z", RecurrenceRule::text(self::rule('1996-02-29 09:00', RecurrenceFrequency::Yearly, interval: 3, until: '2004-12-31')));

        foreach ([
            self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, interval: 3, count: 10),
            self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, interval: 2, byDay: ['TU', 'TH'], until: '1997-12-23'),
            self::rule('1997-09-05 09:00', RecurrenceFrequency::Monthly, byDay: ['1FR'], count: 10),
            self::rule('1997-01-31 09:00', RecurrenceFrequency::Monthly, byMonthDay: [31], until: '1997-08-31'),
            self::rule('1996-02-29 09:00', RecurrenceFrequency::Yearly, count: 3),
            self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU']),
        ] as $recurrence) {
            $read = RecurrenceRule::fromText(RecurrenceRule::text($recurrence));
            $this->assertSame($recurrence->frequency, $read->frequency);
            $this->assertSame($recurrence->interval, $read->interval);
            $this->assertSame($recurrence->byDay, $read->byDay);
            $this->assertSame($recurrence->byMonthDay, $read->byMonthDay);
            $this->assertSame($recurrence->count, $read->count);
            $this->assertSame($recurrence->until, $read->until);
            $this->assertSame($recurrence->start->format('Y-m-d H:i:s e'), $read->start->format('Y-m-d H:i:s e'));
        }
    }

    public function test_a_recurrence_that_never_ends_gives_its_days_through_a_day_after_another_at_most_so_many(): void
    {
        $weekly = self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU']);

        $this->assertSame("DTSTART;TZID=America/New_York:19970902T090000\r\nRRULE:FREQ=WEEKLY;BYDAY=TU", RecurrenceRule::text($weekly));
        $this->assertSame(['1997-09-09', '1997-09-16'], RecurrenceRule::days($weekly, '1997-09-21'));
        $this->assertSame([], RecurrenceRule::days($weekly, '1997-09-08'), 'None where the next day is later.');
        $this->assertSame(['1997-12-30', '1998-01-06'], RecurrenceRule::daysBetween($weekly, '1997-12-23', '1998-01-06', 5), 'After the day, through the other.');
        $this->assertSame(['1997-12-30'], RecurrenceRule::daysBetween($weekly, '1997-12-23', '1998-03-01', 1));
    }

    /**
     * Text a reader of the standard would take that the organization does not offer, or did not write so.
     *
     * @return array<string, array{0: string}>
     */
    public static function foreignTexts(): array
    {
        $start = "DTSTART;TZID=America/New_York:19970902T090000\r\nRRULE:";

        return [
            'a week that starts on Sunday' => [$start.'FREQ=WEEKLY;BYDAY=TU;COUNT=10;WKST=SU'],
            'a part not offered' => [$start.'FREQ=MONTHLY;BYDAY=TU;BYSETPOS=1;COUNT=10'],
            'an hourly frequency' => [$start.'FREQ=HOURLY;COUNT=10'],
            'the parts in another order' => [$start.'FREQ=DAILY;COUNT=10;INTERVAL=2'],
            'an interval of one written out' => [$start.'FREQ=DAILY;INTERVAL=1;COUNT=10'],
            'a second numbered weekday' => [$start.'FREQ=MONTHLY;BYDAY=1TU,3TU;COUNT=10'],
            'a weekday that is not the start\'s' => [$start.'FREQ=WEEKLY;BYDAY=WE;COUNT=10'],
            'lines ended without a carriage return' => ["DTSTART;TZID=America/New_York:19970902T090000\nRRULE:FREQ=DAILY;COUNT=10"],
            'not a rule' => ['nothing'],
        ];
    }

    #[DataProvider('foreignTexts')]
    public function test_text_the_server_did_not_write_is_not_read(string $text): void
    {
        $this->expectException(\LogicException::class);

        RecurrenceRule::fromText($text);
    }

    /**
     * What the organization does not offer from a start, with the field each names.
     *
     * @return array<string, array{0: Recurrence, 1: string}>
     */
    public static function notOffered(): array
    {
        return [
            'both ends' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 3, until: '1997-09-10'), 'recurrence.until'],
            'a weekday on a daily repeat' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, byDay: ['TU'], count: 3), 'recurrence.byDay'],
            'a day of the month on a yearly repeat' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Yearly, byMonthDay: [2], count: 3), 'recurrence.byMonthDay'],
            'weekly days without the start\'s' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['WE', 'TH'], count: 3), 'recurrence.byDay'],
            'a numbered weekday on a weekly repeat' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['1TU'], count: 3), 'recurrence.byDay'],
            'monthly on another day of the month' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Monthly, byMonthDay: [3], count: 3), 'recurrence.byMonthDay'],
            'monthly on another numbered weekday' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Monthly, byDay: ['2TU'], count: 3), 'recurrence.byDay'],
            'monthly on the last weekday where it is not the last' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Monthly, byDay: ['-1TU'], count: 3), 'recurrence.byDay'],
            'monthly on a fifth weekday by its number' => [self::rule('1997-09-30 09:00', RecurrenceFrequency::Monthly, byDay: ['5TU'], count: 3), 'recurrence.byDay'],
            'monthly on both a day and a weekday' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Monthly, byDay: ['1TU'], byMonthDay: [2], count: 3), 'recurrence.byDay'],
            'an interval above 99' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, interval: 100, count: 3), 'recurrence.interval'],
            'a count of the event alone' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 1), 'recurrence.count'],
            'an end on the start\'s day' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, until: '1997-09-02'), 'recurrence.until'],
            'an end before the next event' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], until: '1997-09-05'), 'recurrence.until'],
            '367 events by a count' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 368), 'recurrence.count'],
            '367 events by an end day' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, until: '1998-09-04'), 'recurrence.until'],
        ];
    }

    #[DataProvider('notOffered')]
    public function test_what_the_organization_does_not_offer_is_refused_naming_its_field(Recurrence $recurrence, string $field): void
    {
        $refusal = RecurrenceRule::days($recurrence);

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::InvalidArgument, $refusal->code);
        $this->assertArrayHasKey($field, $refusal->fields);
    }

    public function test_a_repeat_makes_366_events_and_no_more(): void
    {
        $days = RecurrenceRule::days(self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 367));
        $this->assertIsArray($days);
        $this->assertCount(366, $days);
        $this->assertSame('1998-09-03', $days[365]);
        $this->assertIsArray(RecurrenceRule::days(self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, until: '1998-09-03')));
    }

    public function test_a_run_ended_on_a_day_keeps_that_day_by_until_in_place_of_its_count_and_never_before_its_start(): void
    {
        $weekly = self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], count: 10);

        $ended = RecurrenceRule::endingOn($weekly, '1997-09-15');
        $before = RecurrenceRule::endingOn($weekly, '1997-09-01');

        $this->assertSame([null, '1997-09-15'], [$ended->count, $ended->until]);
        $days = RecurrenceRule::days($ended);
        $this->assertIsArray($days);
        $this->assertSame(['1997-09-02', '1997-09-09'], [$weekly->start->format('Y-m-d'), ...$days]);
        $this->assertSame('1997-09-02', $before->until, 'A day before the start is the start\'s own.');
        $this->assertEquals($before, RecurrenceRule::fromText(RecurrenceRule::text($before)), 'A run ended on its first day is read back.');
    }

    public function test_the_last_day_of_a_run_is_its_end_day_or_the_day_of_its_last_counted_event(): void
    {
        $this->assertSame('1997-11-04', RecurrenceRule::lastDay(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], count: 10)));
        $this->assertSame('1997-12-23', RecurrenceRule::lastDay(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], until: '1997-12-23')));
    }

    /**
     * A recurrence moved to a new first meeting, by the days it moved, with the events it holds from there,
     * and the rule it becomes.
     *
     * @return array<string, array{0: Recurrence, 1: string, 2: int, 3: list<string>, 4: list<int>}>
     */
    public static function moves(): array
    {
        return [
            'weekly days each move on by the days moved' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU', 'TH'], count: 10), '1997-09-03 10:00', 1, ['WE', 'FR'], []],
            'one weekday moves by the days moved' => [self::rule('1997-09-07 09:00', RecurrenceFrequency::Weekly, byDay: ['SU'], count: 4), '1997-09-05 09:00', -2, ['FR'], []],
            'monthly by date takes the new day' => [self::rule('1997-09-10 09:00', RecurrenceFrequency::Monthly, byMonthDay: [10], count: 3), '1997-09-12 09:00', 2, [], [12]],
            'monthly by weekday takes the new day\'s weekday and place' => [self::rule('1997-09-13 09:00', RecurrenceFrequency::Monthly, byDay: ['2SA'], count: 3), '1997-09-16 09:00', 3, ['3TU'], []],
            'the last weekday stays the last where it still is' => [self::rule('1997-09-29 09:00', RecurrenceFrequency::Monthly, byDay: ['-1MO'], count: 4), '1997-09-26 09:00', -3, ['-1FR'], []],
            'the last weekday becomes its place where it no longer is' => [self::rule('1997-09-29 09:00', RecurrenceFrequency::Monthly, byDay: ['-1MO'], count: 4), '1997-09-19 09:00', -10, ['3FR'], []],
            'a fifth weekday is the last' => [self::rule('1997-10-01 09:00', RecurrenceFrequency::Monthly, byDay: ['1WE'], count: 3), '1997-10-29 09:00', 28, ['-1WE'], []],
            'daily keeps only the new start' => [self::rule('1997-09-02 09:00', RecurrenceFrequency::Daily, count: 5), '1997-09-04 18:00', 2, [], []],
        ];
    }

    /**
     * @param  list<string>  $byDay  The weekdays it becomes.
     * @param  list<int>  $byMonthDay  The day of the month it becomes.
     */
    #[DataProvider('moves')]
    public function test_a_run_moved_starts_again_from_its_new_first_meeting_and_counts_the_events_from_there(Recurrence $recurrence, string $start, int $days, array $byDay, array $byMonthDay): void
    {
        $moved = RecurrenceRule::movedTo($recurrence, new \DateTimeImmutable($start, new \DateTimeZone(self::ZONE)), $days, 3);

        $this->assertInstanceOf(Recurrence::class, $moved);
        $this->assertSame([$recurrence->frequency, $recurrence->interval, $byDay, $byMonthDay, 3, $start], [$moved->frequency, $moved->interval, $moved->byDay, $moved->byMonthDay, $moved->count, $moved->start->format('Y-m-d H:i')]);
        $this->assertEquals($moved, RecurrenceRule::fromText(RecurrenceRule::text($moved)), 'The rule moved is one the organization offers.');
    }

    public function test_a_run_moved_moves_its_end_day_and_one_event_left_ends_on_the_new_start(): void
    {
        $until = RecurrenceRule::movedTo(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], until: '1997-09-30'), new \DateTimeImmutable('1997-09-12 09:00', new \DateTimeZone(self::ZONE)), 3, 4);
        $alone = RecurrenceRule::movedTo(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU'], count: 4), new \DateTimeImmutable('1997-09-24 09:00', new \DateTimeZone(self::ZONE)), 1, 1);

        $this->assertInstanceOf(Recurrence::class, $until);
        $this->assertSame(['1997-09-12', '1997-09-19', '1997-09-26', '1997-10-03'], RecurrenceRule::occurrences($until));
        $this->assertSame([null, '1997-10-03'], [$until->count, $until->until]);
        $this->assertInstanceOf(Recurrence::class, $alone);
        $this->assertSame([null, '1997-09-24'], [$alone->count, $alone->until]);
        $this->assertSame(['1997-09-24'], RecurrenceRule::occurrences($alone));
    }

    public function test_a_run_moved_to_a_day_its_weekdays_no_longer_hold_is_refused_naming_the_field(): void
    {
        $moved = RecurrenceRule::movedTo(self::rule('1997-09-02 09:00', RecurrenceFrequency::Weekly, byDay: ['TU', 'TH'], count: 4), new \DateTimeImmutable('1997-09-11 09:00', new \DateTimeZone(self::ZONE)), 1, 3);

        $this->assertInstanceOf(Refusal::class, $moved);
        $this->assertSame(['recurrence.byDay'], array_keys($moved->fields));
    }

    /**
     * A recurrence from a start in the zone of the standard's examples.
     *
     * @param  string  $start  The start, `Y-m-d H:i` there.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many.
     * @param  list<string>  $byDay  The weekdays.
     * @param  list<int>  $byMonthDay  The day of the month.
     * @param  ?int  $count  The count.
     * @param  ?string  $until  The end day.
     */
    private static function rule(string $start, RecurrenceFrequency $frequency, int $interval = 1, array $byDay = [], array $byMonthDay = [], ?int $count = null, ?string $until = null): Recurrence
    {
        return new Recurrence($frequency, $interval, $byDay, $byMonthDay, $count, $until, new \DateTimeImmutable($start, new \DateTimeZone(self::ZONE)));
    }
}
