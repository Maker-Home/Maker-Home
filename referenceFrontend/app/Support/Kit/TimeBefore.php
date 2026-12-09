<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Illuminate\Http\Request;

/**
 * The kit's field of a time before a start, `<x-time-before>` (docs/design.md EVT-7): an amount and a unit,
 * hours or days, typed as `<field>[amount]` and `<field>[unit]`, and sent as whole hours. Hours that are a
 * whole number of days, one or more, are drawn in days, and any other in hours, so 48 reads "2 days" and 5
 * reads "5 hours". An amount left empty is none, which the form's caller sends as it sends an empty field.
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

    /** The units, as the select offers them. */
    public const array UNITS = [self::HOURS => 'hours', self::DAYS => 'days'];

    /** Hours in a day. */
    private const int DAY = 24;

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
}
