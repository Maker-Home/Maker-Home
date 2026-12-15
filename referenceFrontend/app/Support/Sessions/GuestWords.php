<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * How a page says a session's counts with the guests apart (docs/design.md EVT-9): "8, and 4 guests" in a
 * fact, "8 registered and 4 guests" in a line, only for a session whose registrations bring any guests.
 * The counts are the server's; nothing is worked out here.
 */
final readonly class GuestWords
{
    /**
     * "1 guest", "4 guests".
     *
     * @param  int  $guests  How many.
     */
    public static function guests(int $guests): string
    {
        return $guests.' '.($guests === 1 ? 'guest' : 'guests');
    }

    /**
     * The guests a count says beside it: null where the session brings none, or the server gives no count.
     *
     * @param  ?int  $registeredGuests  How many guests the session's registrations bring.
     * @param  ?int  $guests  The guests of this count.
     */
    public static function apart(?int $registeredGuests, ?int $guests): ?string
    {
        return $registeredGuests === null || $registeredGuests < 1 || $guests === null ? null : self::guests($guests);
    }

    /**
     * A fact's value: "8", or "8, and 4 guests".
     *
     * @param  int  $people  The count of people.
     * @param  ?string  $guests  The guests apart ({@see self::apart()}); null for none.
     */
    public static function formatDetail(int $people, ?string $guests): string
    {
        return $guests === null ? (string) $people : $people.', and '.$guests;
    }
}
