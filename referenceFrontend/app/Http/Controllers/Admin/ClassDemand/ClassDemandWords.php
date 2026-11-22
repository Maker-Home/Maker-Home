<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\CourseDemand;
use App\ApiClient\TimeOfDay;
use App\ApiClient\Weekday;
use App\Support\Portal\ClassRequestWords;

/**
 * What the pages of Class demand say of a request and of a course's demand (docs/design.md EVT-17,
 * EVT-20): the days and the times that suit, each list in the order of the week and of the day, with
 * "Any day" or "Any time" for one left empty, as the member's own pages say them; a course's totals of
 * the days and the times its requests named, each with its count, the few that suit most or every one;
 * the recent classes as how many of them began with someone still waiting; and a course's status.
 */
final class ClassDemandWords
{
    /** A course's status where it needs a teacher. */
    public const string NEEDS_TEACHER = 'Needs a teacher';

    /** A course's status where it does not meet its demand. */
    public const string NOT_MEETING_DEMAND = 'Not meeting demand';

    /** A course's status where it needs more instructors. */
    public const string NEEDS_INSTRUCTORS = 'Needs more instructors';

    /** The most days a course's row names. */
    private const int ROW_DAYS = 3;

    /** The most times a course's row names. */
    private const int ROW_TIMES = 2;

    /**
     * The days that suit.
     *
     * @param  list<Weekday|string>  $weekdays  As the server answers them.
     */
    public static function days(array $weekdays): string
    {
        $named = self::chosen(ClassRequestWords::WEEKDAYS, $weekdays);

        return $named === [] ? ClassRequestWords::ANY_DAY : implode(', ', $named);
    }

    /**
     * The times that suit.
     *
     * @param  list<TimeOfDay|string>  $timesOfDay  As the server answers them.
     */
    public static function times(array $timesOfDay): string
    {
        $named = self::chosen(ClassRequestWords::TIMES, $timesOfDay);

        return $named === [] ? ClassRequestWords::ANY_TIME : implode(', ', $named);
    }

    /**
     * The recent classes looked at: "None", or "2 of 3 had a waitlist".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function recent(CourseDemand $demand): string
    {
        if ($demand->recentClassCount === 0) {
            return 'None';
        }

        return $demand->recentClassesWaiting.' of '.$demand->recentClassCount.' had a waitlist';
    }

    /**
     * Why a course is not meeting demand: "2 of 4 recent classes had a waitlist".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function waitingReason(CourseDemand $demand): string
    {
        return $demand->recentClassesWaiting.' of '.$demand->recentClassCount.' recent '.($demand->recentClassCount === 1 ? 'class' : 'classes').' had a waitlist';
    }

    /**
     * The days that suit most of the people interested, as a course's row says them: "Saturday 4, Sunday
     * 3". Those named by half of them or more, most first, or, where none is, those named most; at most
     * three. "Any day" where every day was named as often; empty where nobody is interested.
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function mostDays(CourseDemand $demand): string
    {
        return self::most(ClassRequestWords::WEEKDAYS, $demand->weekdays, $demand->requestCount, self::ROW_DAYS, ClassRequestWords::ANY_DAY);
    }

    /**
     * The times that suit most of the people interested, as {@see self::mostDays()} says the days: "Evening
     * 5", at most two, or "Any time".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function mostTimes(CourseDemand $demand): string
    {
        return self::most(ClassRequestWords::TIMES, $demand->timesOfDay, $demand->requestCount, self::ROW_TIMES, ClassRequestWords::ANY_TIME);
    }

    /**
     * How many people are interested and what suits most of them, as one line: "5 people interested ·
     * Saturday 4, Sunday 3 · Evening 5", or "Nobody is interested yet.".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function interest(CourseDemand $demand): string
    {
        if ($demand->requestCount === 0) {
            return 'Nobody is interested yet.';
        }

        return implode(' · ', array_filter([
            $demand->requestCount.' '.($demand->requestCount === 1 ? 'person' : 'people').' interested',
            self::mostDays($demand),
            self::mostTimes($demand),
        ], static fn (string $part): bool => $part !== ''));
    }

    /**
     * Every day of the week with its count, in the order of the week: "Monday 2, Tuesday 0, ...".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function everyDay(CourseDemand $demand): string
    {
        return self::counted(ClassRequestWords::WEEKDAYS, $demand->weekdays);
    }

    /**
     * Every time of day with its count, in the order of the day: "Morning 1, Afternoon 0, Evening 5".
     *
     * @param  CourseDemand  $demand  The course's demand.
     */
    public static function everyTime(CourseDemand $demand): string
    {
        return self::counted(ClassRequestWords::TIMES, $demand->timesOfDay);
    }

    /**
     * A course's status, each a short phrase: none where it needs nothing.
     *
     * @param  ?CourseDemand  $demand  The course's demand; null where it was not given.
     * @return list<string>
     */
    public static function status(?CourseDemand $demand): array
    {
        if ($demand === null) {
            return [];
        }
        $status = [];
        if ($demand->needsTeacher) {
            $status[] = self::NEEDS_TEACHER;
        }
        if ($demand->notMeetingDemand) {
            $status[] = self::NOT_MEETING_DEMAND;
        }

        return $status;
    }

    /**
     * Each value's words with its count, in the order of the list of words, a value not counted as 0.
     *
     * @param  array<string, string>  $words  Each value's words, in order.
     * @param  array<string, int>  $counts  Each value's count, as the server answers them.
     */
    private static function counted(array $words, array $counts): string
    {
        $lines = [];
        foreach ($words as $value => $word) {
            $lines[] = $word.' '.($counts[$value] ?? 0);
        }

        return implode(', ', $lines);
    }

    /**
     * The values that suit most, each with its count, most first and in the order of the list of words
     * where two are named as often.
     *
     * @param  array<string, string>  $words  Each value's words, in order.
     * @param  array<string, int>  $counts  Each value's count, as the server answers them.
     * @param  int  $people  How many people are interested.
     * @param  int  $limit  The most values named.
     * @param  string  $any  What is said where every value was named as often.
     */
    private static function most(array $words, array $counts, int $people, int $limit, string $any): string
    {
        $named = [];
        $highest = 0;
        $lowest = PHP_INT_MAX;
        foreach (array_keys($words) as $value) {
            $named[$value] = $counts[$value] ?? 0;
            $highest = max($highest, $named[$value]);
            $lowest = min($lowest, $named[$value]);
        }
        if ($people === 0 || $highest === 0) {
            return '';
        }
        if ($lowest === $highest) {
            return $any;
        }
        $order = array_flip(array_keys($words));
        uksort($named, static fn (string $a, string $b): int => [$named[$b], $order[$a]] <=> [$named[$a], $order[$b]]);
        $most = array_filter($named, static fn (int $count): bool => $count * 2 >= $people);
        if ($most === []) {
            $most = array_filter($named, static fn (int $count): bool => $count === $highest);
        }
        $lines = [];
        foreach (array_slice($most, 0, $limit, true) as $value => $count) {
            $lines[] = $words[$value].' '.$count;
        }

        return implode(', ', $lines);
    }

    /**
     * The words of the values given, in the order of the list of words, each once.
     *
     * @param  array<string, string>  $words  Each value's words, in order.
     * @param  list<\BackedEnum|string>  $given  The values, as the server answers them.
     * @return list<string>
     */
    private static function chosen(array $words, array $given): array
    {
        $values = array_map(static fn (\BackedEnum|string $value): string => $value instanceof \BackedEnum ? (string) $value->value : $value, $given);
        $named = [];
        foreach ($words as $value => $word) {
            if (in_array($value, $values, true)) {
                $named[] = $word;
            }
        }

        return $named;
    }
}
