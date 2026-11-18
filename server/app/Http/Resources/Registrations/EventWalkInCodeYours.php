<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarToSign;

/**
 * What an event walk-in code is to the signed-in caller who reads it (docs/design.md EVT-40), in the types
 * the event's own answer about the caller uses: whether registering with it now would pass every check
 * before the payment, worked out with what the code lifts, and where not, what is missing; and the
 * agreement the event asks that they have still to sign, which keeps them from nothing.
 */
final readonly class EventWalkInCodeYours
{
    /**
     * @param  bool  $mayRegister  Whether registering for themselves with the code now would pass every check before the payment.
     * @param  ?CalendarMissing  $missing  What keeps them from registering with it now: `walkInCodeRefused` where the code no longer lets them in, or the first check it does not lift that refuses; null where they may.
     * @param  ?CalendarToSign  $toSign  The agreement the event asks that they have still to sign; null where it asks none or they are current in it.
     */
    public function __construct(
        public bool $mayRegister,
        public ?CalendarMissing $missing,
        public ?CalendarToSign $toSign,
    ) {}
}
