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
 * "Any day" or "Any time" for one left empty, as the member's own pages say them; the recent classes
 * as how many of them began with someone still waiting; and a course's status.
 */
final class ClassDemandWords
{
    /** A course's status where it needs a teacher. */
    public const string NEEDS_TEACHER = 'Needs a teacher';

    /** A course's status where it does not meet its demand. */
    public const string NOT_MEETING_DEMAND = 'Not meeting demand';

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
