<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Illuminate\Http\Request;

/**
 * The kit's field of a time with a unit, `<x-time-before>` (EVT-7, ADM-21): an amount and a
 * unit, typed as `<field>[amount]` and `<field>[unit]`. A time before a start is hours or days, sent as whole
 * hours: hours that are a whole number of days, one or more, are drawn in days, and any other in hours, so 48
 * reads "2 days" and 5 reads "5 hours". A time the server keeps in seconds is minutes, hours or days, sent as
 * seconds, drawn in the largest of them that holds it whole: 600 reads "10 minutes", 7200 "2 hours" and 86400
 * "1 day", and one that is no whole number of minutes reads in seconds. An amount left empty is none, which
 * the form's caller sends as it sends an empty field.
 */
final readonly class TimeBefore
{
    /** The part of the field the amount is typed in. */
    public const string AMOUNT = 'amount';

    /** The part of the field the unit is chosen in. */
    public const string UNIT = 'unit';

    /** The unit of hours. */
    public const string HOURS = 'hours';

    /** The unit of days. */
    public const string DAYS = 'days';

    /** The unit of minutes, for a time kept in seconds. */
    public const string MINUTES = 'minutes';

    /** The unit of seconds, offered only for a time kept in seconds that is no whole number of minutes. */
    public const string SECONDS = 'seconds';

    /** The units of a time before a start, as the select offers them. */
    public const array UNITS = [self::HOURS => 'hours', self::DAYS => 'days'];

    /** @var array<string, int> The units of a time kept in seconds, as the select offers them, each with its seconds. */
    public const array SECOND_UNITS = [self::MINUTES => 60, self::HOURS => 3_600, self::DAYS => 86_400];

    /** Hours in a day. */
    private const int DAY = 24;

    /** Seconds in an hour: a time before a start the server keeps in seconds is drawn and typed in whole hours. */
    public const int HOUR = 3_600;

    /** What a person is told of an amount that is not a whole number. */
    public const string NOT_WHOLE = 'Enter a whole number, or leave it empty.';

    /**
     * How some hours are drawn: in days where they are a whole number of days of one or more, else in hours;
     * empty in hours for none.
     *
     * @param  ?int  $hours  The hours; null for none.
     * @return array{amount: string, unit: string}
     */
    public static function drawn(?int $hours): array
    {
        if ($hours === null) {
            return [self::AMOUNT => '', self::UNIT => self::HOURS];
        }
        if ($hours >= self::DAY && $hours % self::DAY === 0) {
            return [self::AMOUNT => (string) intdiv($hours, self::DAY), self::UNIT => self::DAYS];
        }

        return [self::AMOUNT => (string) $hours, self::UNIT => self::HOURS];
    }

    /**
     * The whole hours of a time before a start the server keeps in seconds, as the field draws it: a part of an
     * hour is left out.
     *
     * @param  ?int  $seconds  The seconds; null for none.
     * @return ($seconds is null ? null : int)
     */
    public static function hoursOf(?int $seconds): ?int
    {
        return $seconds === null ? null : intdiv($seconds, self::HOUR);
    }

    /**
     * How some seconds are drawn: in the largest of days, hours and minutes that holds them whole, and in
     * seconds where none does; empty in minutes for none.
     *
     * @param  ?int  $seconds  The seconds; null for none.
     * @return array{amount: string, unit: string}
     */
    public static function drawnSeconds(?int $seconds): array
    {
        if ($seconds === null) {
            return [self::AMOUNT => '', self::UNIT => self::MINUTES];
        }
        foreach (array_reverse(self::SECOND_UNITS, true) as $unit => $each) {
            if ($seconds >= $each && $seconds % $each === 0) {
                return [self::AMOUNT => (string) intdiv($seconds, $each), self::UNIT => $unit];
            }
        }

        return [self::AMOUNT => (string) $seconds, self::UNIT => $seconds === 0 ? self::MINUTES : self::SECONDS];
    }

    /**
     * The units a select offers for a time kept in seconds: minutes, hours and days, and seconds before them
     * where the time is drawn or was typed in seconds.
     *
     * @param  string  $unit  The unit drawn.
     * @return array<string, string>
     */
    public static function secondUnits(string $unit): array
    {
        $units = array_combine(array_keys(self::SECOND_UNITS), array_keys(self::SECOND_UNITS));

        return $unit === self::SECONDS ? [self::SECONDS => self::SECONDS, ...$units] : $units;
    }

    /**
     * Whether the form drew the field at all: a field drawn disabled sends nothing.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     */
    public static function sent(Request $request, string $field): bool
    {
        return is_array($request->request->all()[$field] ?? null);
    }

    /**
     * The hours typed, read from the amount and the unit.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name, as the operation names it.
     * @return int|string|null The whole hours; null for an amount left empty; {@see NOT_WHOLE} for one that
     *                         is not a whole number of at most six digits, which the caller marks on the field.
     */
    public static function hours(Request $request, string $field): int|string|null
    {
        $parts = $request->request->all()[$field] ?? null;
        if (! is_array($parts)) {
            return null;
        }
        $amount = is_string($parts[self::AMOUNT] ?? null) ? trim($parts[self::AMOUNT]) : '';
        if ($amount === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,6}$/', $amount) !== 1) {
            return self::NOT_WHOLE;
        }
        $unit = ($parts[self::UNIT] ?? null) === self::DAYS ? self::DAY : 1;

        return (int) $amount * $unit;
    }

    /**
     * The seconds typed, read from the amount and the unit, minutes, hours, days or seconds.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name, as the operation names it.
     * @return int|string|null The whole seconds; null for an amount left empty; {@see NOT_WHOLE} for one
     *                         that is not a whole number of at most six digits of its unit, which the caller
     *                         marks on the field.
     */
    public static function seconds(Request $request, string $field): int|string|null
    {
        $parts = $request->request->all()[$field] ?? null;
        if (! is_array($parts)) {
            return null;
        }
        $amount = is_string($parts[self::AMOUNT] ?? null) ? trim($parts[self::AMOUNT]) : '';
        if ($amount === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,6}$/', $amount) !== 1) {
            return self::NOT_WHOLE;
        }
        $unit = $parts[self::UNIT] ?? null;
        $each = is_string($unit) ? (self::SECOND_UNITS[$unit] ?? ($unit === self::SECONDS ? 1 : null)) : null;

        return (int) $amount * ($each ?? self::SECOND_UNITS[self::MINUTES]);
    }
}
