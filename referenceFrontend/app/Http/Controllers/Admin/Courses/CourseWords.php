<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\AgeLine;
use App\ApiClient\Money;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Words;

/**
 * A course's facts as its screens say them (docs/design.md EVT-1, EVT-5, AGE-4). A default the course
 * does not give reads "No default", which is never the same as zero: a price of zero reads "Free", and a
 * materials fee of zero "None". An age band is said from the ages readCourse answers for it, and its line
 * as a plain answer to whether a person of that band may attend; a line a newer server sends that this
 * frontend does not know reads as its own words.
 */
final class CourseWords
{
    /** What a default the course does not give reads. */
    public const string NO_DEFAULT = 'No default';

    /** The three answers for one band, in the order the form offers them. */
    public const array LINES = [
        'alone' => 'On their own',
        'withGuardian' => 'With a guardian',
        'notAtAll' => 'Not at all',
    ];

    /**
     * A default price as a page shows it.
     *
     * @param  ?Money  $price  The price the API answered; null for no default.
     */
    public static function price(?Money $price): string
    {
        if ($price === null) {
            return self::NO_DEFAULT;
        }

        return $price->amount === 0 ? 'Free' : MoneyAmount::shown($price->amount, $price->currency);
    }

    /**
     * A default materials fee as a page shows it.
     *
     * @param  ?Money  $fee  The fee the API answered; null for no default.
     */
    public static function fee(?Money $fee): string
    {
        if ($fee === null) {
            return self::NO_DEFAULT;
        }

        return $fee->amount === 0 ? 'None' : MoneyAmount::shown($fee->amount, $fee->currency);
    }

    /**
     * A default length of a meeting as a page shows it: hours and minutes, and seconds where there are any.
     *
     * @param  ?int  $seconds  The length the API answered; null for no default.
     */
    public static function length(?int $seconds): string
    {
        if ($seconds === null) {
            return self::NO_DEFAULT;
        }
        $parts = [];
        foreach (['hour' => 3600, 'minute' => 60, 'second' => 1] as $unit => $size) {
            $count = intdiv($seconds, $size);
            $seconds %= $size;
            if ($count > 0) {
                $parts[] = $count.' '.$unit.($count === 1 ? '' : 's');
            }
        }

        return $parts === [] ? '0 minutes' : implode(' ', $parts);
    }

    /**
     * Default seats as a page shows them.
     *
     * @param  ?int  $seats  The seats the API answered; null for no default.
     */
    public static function seats(?int $seats): string
    {
        return $seats === null ? self::NO_DEFAULT : (string) $seats;
    }

    /**
     * An age band, from the ages it runs between: "Under 12", "12 to 17", "18 and over".
     *
     * @param  int  $fromAge  The age the band starts at.
     * @param  ?int  $untilAge  The first age past the band; null for the last band.
     */
    public static function band(int $fromAge, ?int $untilAge): string
    {
        if ($untilAge === null) {
            return $fromAge === 0 ? 'Every age' : $fromAge.' and over';
        }
        if ($fromAge === 0) {
            return 'Under '.$untilAge;
        }

        return $untilAge - 1 === $fromAge ? 'Age '.$fromAge : $fromAge.' to '.($untilAge - 1);
    }

    /**
     * A band's line as a page shows it: whether a person of the band may attend a class of the course.
     *
     * @param  AgeLine|string  $line  The line the API answered.
     */
    public static function line(AgeLine|string $line): string
    {
        $value = $line instanceof AgeLine ? $line->value : $line;

        return self::LINES[$value] ?? Words::of($value);
    }
}
