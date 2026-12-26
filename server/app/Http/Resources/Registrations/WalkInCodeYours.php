<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Calendar\SessionMissing;
use App\Http\Resources\Calendar\SessionOther;
use App\Http\Resources\Calendar\SessionToSign;
use App\Support\Contract\Example;

/**
 * What a walk-in code is to the signed-in caller who reads it (EVT-40), in the types
 * the session's own answer about the caller uses: whether registering with it now would pass every check
 * before the payment, worked out with what the code lifts, and where not, what is missing; and what the
 * session asks that they have still to sign, which keeps them from nothing; and the other people they may
 * register with it.
 */
#[Example(['mayRegister' => false])]
final readonly class WalkInCodeYours
{
    /**
     * @param  bool  $mayRegister  Whether registering for themselves with the code now would pass every check before the payment.
     * @param  ?SessionMissing  $missing  What keeps them from registering with it now: `walkInCodeRefused` where the code has stopped letting them in, or the first check it does not lift that refuses; null where they may.
     * @param  list<SessionToSign>  $toSign  What the session asks the caller to sign that they have not: the agreements its place requires where it asks them, then each agreement its program asks, each by its document, its current version and that version's title. Empty where nothing is left to sign.
     * @param  list<SessionOther>  $others  The other people the caller may register with the code, the people of their household and the children they are guardian of, adults first and then by name, at most 25, each with whether registering them with it now would pass every check asked of them alone, with what the code lifts; empty for a caller who may register nobody else.
     */
    public function __construct(
        public bool $mayRegister,
        public ?SessionMissing $missing,
        public array $toSign,
        public array $others = [],
    ) {}
}
