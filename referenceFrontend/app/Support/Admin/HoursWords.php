<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\HoursPeriod;
use App\ApiClient\Weekday;

/**
 * The one place weekly hours are put in words (docs/design.md ACC-16, MEM-3): a plan's hours and an
 * area's, as the API answers them, wall-clock times in the organization's time zone. A period reads
 * "Monday 9:00 am – 9:00 pm", and `24:00`, the end of the day, reads "midnight". For a person choosing a
 * plan the periods are put short: consecutive days with the same periods are one line ("Monday to Friday
 * 9:00 am – 5:00 pm"), and the lines are joined with "; ". Nothing here works out whether a moment is
 * inside the hours: that is the server's alone.
 */
final class HoursWords
{
    /** The days of the week in words, Monday first, by the day's value. */
    public const array DAYS = [
        'monday' => 'Monday',
        'tuesday' => 'Tuesday',
        'wednesday' => 'Wednesday',
        'thursday' => 'Thursday',
        'friday' => 'Friday',
        'saturday' => 'Saturday',
        'sunday' => 'Sunday',
    ];

    /** What stands between a period's opening and its closing. */
    private const string BETWEEN = ' – ';

    /**
     * One period in words: its day, then when it opens and closes.
     *
     * @param  HoursPeriod  $period  The period, as the API answered it.
     */
    public static function period(HoursPeriod $period): string
    {
        return self::day($period->dayOfWeek).' '.self::span($period);
    }

    /**
     * The periods put short, for a person choosing a plan: one line for each run of consecutive days that
     * have the same periods, the lines joined with "; ". Empty where there are none.
     *
     * @param  list<HoursPeriod>  $periods  The periods, as the API answered them.
     */
    public static function short(array $periods): string
    {
        $byDay = [];
        foreach ($periods as $period) {
            $byDay[self::dayValue($period->dayOfWeek)][] = self::span($period);
        }
        $runs = [];
        foreach (array_keys(self::DAYS) as $day) {
            if (! isset($byDay[$day])) {
                $runs[] = null;

                continue;
            }
            $said = implode(', ', $byDay[$day]);
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last] !== null && $runs[$last]['said'] === $said) {
                $runs[$last]['to'] = $day;
            } else {
                $runs[] = ['from' => $day, 'to' => $day, 'said' => $said];
            }
        }
        $lines = [];
        foreach (array_filter($runs) as $run) {
            $lines[] = self::days($run['from'], $run['to']).' '.$run['said'];
        }
        foreach (array_diff_key($byDay, self::DAYS) as $day => $spans) {
            $lines[] = self::day((string) $day).' '.implode(', ', $spans);
        }

        return implode('; ', $lines);
    }

    /**
     * A day in words.
     *
     * @param  Weekday|string  $day  The day, as a case of the client's enum or as the text the API sent.
     */
    public static function day(Weekday|string $day): string
    {
        $value = self::dayValue($day);

        return self::DAYS[$value] ?? Words::of($value);
    }

    /**
     * A wall-clock time in words: "9:00 am", "12:30 pm", and `24:00` as "midnight". A value that is not
     * `HH:MM` is shown as it came.
     *
     * @param  string  $time  The time as `HH:MM`, from `00:00` to `24:00`.
     */
    public static function time(string $time): string
    {
        if (preg_match('/^(\d{2}):(\d{2})$/D', $time, $parts) !== 1) {
            return $time;
        }
        $hour = (int) $parts[1];
        if ($hour === 24) {
            return 'midnight';
        }
        $shown = $hour % 12 === 0 ? 12 : $hour % 12;

        return $shown.':'.$parts[2].' '.($hour < 12 ? 'am' : 'pm');
    }

    /**
     * When a period opens and closes, without its day.
     *
     * @param  HoursPeriod  $period  The period.
     */
    private static function span(HoursPeriod $period): string
    {
        return self::time($period->opens).self::BETWEEN.self::time($period->closes);
    }

    /**
     * A run of days in words: one day by itself, two as "Saturday and Sunday", more as "Monday to Friday".
     *
     * @param  string  $from  The first day's value.
     * @param  string  $to  The last day's value.
     */
    private static function days(string $from, string $to): string
    {
        if ($from === $to) {
            return self::day($from);
        }
        $order = array_flip(array_keys(self::DAYS));

        return self::day($from).($order[$to] - $order[$from] === 1 ? ' and ' : ' to ').self::day($to);
    }

    /**
     * A day's value.
     *
     * @param  Weekday|string  $day  The day.
     */
    private static function dayValue(Weekday|string $day): string
    {
        return $day instanceof Weekday ? $day->value : $day;
    }
}
