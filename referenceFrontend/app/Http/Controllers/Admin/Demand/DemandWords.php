<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ProgramDemand;
use App\ApiClient\TimeOfDay;
use App\ApiClient\Weekday;
use App\Support\Portal\SessionRequestWords;

/**
 * What the Demand pages say of a request and of a program's demand (docs/design.md EVT-17,
 * EVT-20): the days and the times that suit, each list in the order of the week and of the day, with
 * "Any day" or "Any time" for one left empty, as the member's own pages say them; a program's totals of
 * the days and the times its requests named, each with its count, the few that suit most or every one;
 * the recent classes as how many of them began with someone still waiting; and a program's status.
 */
final class DemandWords
{
    /** A program's status where it needs a teacher. */
    public const string NEEDS_TEACHER = 'Needs a teacher';

    /** A program's status where it does not meet its demand. */
    public const string UNMET_DEMAND = 'Unmet demand';

    /** A program's status where it needs more instructors. */
    public const string NEEDS_INSTRUCTORS = 'Needs more instructors';

    /** The most days a program's row names. */
    private const int ROW_DAYS = 3;

    /** The most times a program's row names. */
    private const int ROW_TIMES = 2;

    /**
     * The days that suit.
     *
     * @param  list<Weekday|string>  $weekdays  As the server answers them.
     */
    public static function days(array $weekdays): string
    {
        $named = self::chosen(SessionRequestWords::WEEKDAYS, $weekdays);

        return $named === [] ? SessionRequestWords::ANY_DAY : implode(', ', $named);
    }

    /**
     * The times that suit.
     *
     * @param  list<TimeOfDay|string>  $timesOfDay  As the server answers them.
     */
    public static function times(array $timesOfDay): string
    {
        $named = self::chosen(SessionRequestWords::TIMES, $timesOfDay);

        return $named === [] ? SessionRequestWords::ANY_TIME : implode(', ', $named);
    }

    /**
     * The recent classes looked at: "None", or "2 of 3 had a waitlist".
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function recent(ProgramDemand $demand): string
    {
        if ($demand->recentSessionCount === 0) {
            return 'None';
        }

        return $demand->recentSessionsWaiting.' of '.$demand->recentSessionCount.' had a waitlist';
    }

    /**
     * Why a program has unmet demand: "2 of 4 recent classes had a waitlist".
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function waitingReason(ProgramDemand $demand): string
    {
        return $demand->recentSessionsWaiting.' of '.$demand->recentSessionCount.' recent '.($demand->recentSessionCount === 1 ? 'class' : 'classes').' had a waitlist';
    }

    /**
     * The days that suit most of the people interested, as a program's row says them: "Saturday 4, Sunday
     * 3". Those named by half of them or more, most first, or, where none is, those named most; at most
     * three. "Any day" where every day was named as often; empty where nobody is interested.
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function mostDays(ProgramDemand $demand): string
    {
        return self::most(SessionRequestWords::WEEKDAYS, $demand->weekdays, $demand->requestCount, self::ROW_DAYS, SessionRequestWords::ANY_DAY);
    }

    /**
     * The times that suit most of the people interested, as {@see self::mostDays()} says the days: "Evening
     * 5", at most two, or "Any time".
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function mostTimes(ProgramDemand $demand): string
    {
        return self::most(SessionRequestWords::TIMES, $demand->timesOfDay, $demand->requestCount, self::ROW_TIMES, SessionRequestWords::ANY_TIME);
    }

    /**
     * How many people are interested and what suits most of them, as one line: "5 people interested ·
     * Saturday 4, Sunday 3 · Evening 5", or "Nobody is interested yet.".
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function interest(ProgramDemand $demand): string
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
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function everyDay(ProgramDemand $demand): string
    {
        return self::counted(SessionRequestWords::WEEKDAYS, $demand->weekdays);
    }

    /**
     * Every time of day with its count, in the order of the day: "Morning 1, Afternoon 0, Evening 5".
     *
     * @param  ProgramDemand  $demand  The program's demand.
     */
    public static function everyTime(ProgramDemand $demand): string
    {
        return self::counted(SessionRequestWords::TIMES, $demand->timesOfDay);
    }

    /**
     * A program's status, each a short phrase: none where it needs nothing.
     *
     * @param  ?ProgramDemand  $demand  The program's demand; null where it was not given.
     * @return list<string>
     */
    public static function status(?ProgramDemand $demand): array
    {
        if ($demand === null) {
            return [];
        }
        $status = [];
        if ($demand->needsTeacher) {
            $status[] = self::NEEDS_TEACHER;
        }
        if ($demand->unmetDemand) {
            $status[] = self::UNMET_DEMAND;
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
