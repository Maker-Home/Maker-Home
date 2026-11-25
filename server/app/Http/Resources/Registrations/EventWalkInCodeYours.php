<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarOther;
use App\Http\Resources\Calendar\CalendarToSign;

/**
 * What an event walk-in code is to the signed-in caller who reads it (docs/design.md EVT-40), in the types
 * the event's own answer about the caller uses: whether registering with it now would pass every check
 * before the payment, worked out with what the code lifts, and where not, what is missing; and what the
 * event asks that they have still to sign, which keeps them from nothing; and the other people they may
 * register with it.
 */
final readonly class EventWalkInCodeYours
{
    /**
     * @param  bool  $mayRegister  Whether registering for themselves with the code now would pass every check before the payment.
     * @param  ?CalendarMissing  $missing  What keeps them from registering with it now: `walkInCodeRefused` where the code no longer lets them in, or the first check it does not lift that refuses; null where they may.
     * @param  list<CalendarToSign>  $toSign  What the event asks the caller to sign that they have not: the agreements its place requires where it asks them, then each agreement its course asks, each by its document, its current version and that version's title. Empty where nothing is left to sign.
     * @param  list<CalendarOther>  $others  The other people the caller may register with the code, the people of their household and the children they are guardian of, adults first and then by name, at most 25, each with whether registering them with it now would pass every check asked of them alone, with what the code lifts; empty for a caller who may register nobody else.
     */
    public function __construct(
        public bool $mayRegister,
        public ?CalendarMissing $missing,
        public array $toSign,
        public array $others = [],
    ) {}
}
