<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

/**
 * The on/off for whether an event asks the agreements the place it is held in requires (docs/design.md EVT-1,
 * AGR-5), as a course sends it for its classes and a general event for itself. Its words, said once here, are
 * the words of every operation that takes it.
 */
final class AgreementsAskedFields
{
    /** The field. */
    public const string FIELD = 'agreementsAsked';

    /** What a course's on/off is. */
    public const string COURSE_WORDS = 'Whether every class of the course asks the agreements the place it is held in requires: its area\'s and each area\'s above it; held elsewhere or with no place, what the areas at the top list; online, none. The course\'s own documents are asked either way, and a door asks what its area requires either way.';

    /** What a general event's on/off is. */
    public const string EVENT_WORDS = 'Whether a general event asks the agreements the place it is held in requires: its area\'s and each area\'s above it; held elsewhere or with no place, what the areas at the top list; online, none. A door asks what its area requires either way.';

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', 'boolean:strict']];
    }

    /**
     * The on/off as sent; null where it was not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): ?bool
    {
        $sent = $body[self::FIELD] ?? null;

        return is_bool($sent) ? $sent : null;
    }
}
