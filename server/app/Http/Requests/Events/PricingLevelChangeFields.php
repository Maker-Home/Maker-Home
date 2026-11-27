<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

/**
 * Until when a person changes the pricing level of their own registration (docs/design.md EVT-44), as a
 * course sends it for its classes and a general event for itself: a number of hours before the first
 * meeting, null where a person may not change it. Its words, said once here, are the words of every
 * operation that takes it.
 */
final class PricingLevelChangeFields
{
    /** The field. */
    public const string FIELD = 'pricingLevelChangeHoursBefore';

    /** The most hours: a year. */
    public const int MOST_HOURS = 8760;

    /** What the field is. */
    public const string WORDS = 'Until how many hours before the first meeting a person changes the pricing level of their own registration, their child\'s, or one they registered and paid for, from 0 to 8760; null where a person may not change it. An admin who manages events, and an instructor of the class, change it until attendance is submitted whatever it says. It matters only where several levels are offered.';

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_HOURS]];
    }

    /**
     * Whether the field was sent, as a number or as null.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function sent(array $body): bool
    {
        return array_key_exists(self::FIELD, $body);
    }

    /**
     * The hours as sent; null where none were sent or null was.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): ?int
    {
        $sent = $body[self::FIELD] ?? null;

        return is_int($sent) ? $sent : null;
    }
}
