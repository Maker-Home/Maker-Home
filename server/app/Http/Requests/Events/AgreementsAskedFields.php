<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

/**
 * The on/off for whether a general event asks the agreements required for classes and events and those the
 * place it is held in requires (docs/design.md EVT-1, AGR-4, AGR-5). A class always asks them, and is never sent
 * it. Its words, said once here, are the words of every operation that takes it.
 */
final class AgreementsAskedFields
{
    /** The field. */
    public const string FIELD = 'agreementsAsked';

    /** What a general event's on/off is. */
    public const string EVENT_WORDS = 'Whether a general event asks the agreements required for classes and events, then those the place it is held in requires: its area\'s and each area\'s above it; held elsewhere or with no place, what the areas at the top list; online, none. A door asks what it asks either way. An event that asks agreements takes no guests.';

    /** What a person reads where a class is sent the on/off. */
    public const string CLASS_WORDS = 'A class always asks the agreements. Only a general event can ask none.';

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
