<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * An event walk-in code, as the API gives it (docs/design.md EVT-40): the event it lets a person into, when
 * it was made and when it runs out, and where it stands now. Its secret is given once, by the press that
 * makes it, and never again. Who made it, and the registration made with it, are given to who lists an
 * event's codes. What the code is to the caller is given by the read, to a caller who is signed in.
 */
final readonly class EventWalkInCode
{
    /**
     * @param  PublicId  $id  The code's id, which alone is no credential.
     * @param  PublicId  $eventId  The event it lets a person into.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  EventWalkInCodeStatus  $status  Where it stands now: `open` while it still lets a person register with it, `paying` while a person who took its seat pays, `used` once they are on the roster, and `ended` otherwise.
     * @param  ?string  $secret  Its secret, 256 random bits, which with its id is the credential a person registers with: given only by the press that made it, and left out of every other answer.
     * @param  ?PersonSummary  $createdBy  The instructor who made it: in a list of an event's codes alone, and left out to a caller who may not see their name.
     * @param  ?EventWalkInCodeRegistration  $registration  The registration made with it, once it is used: in a list of an event's codes alone.
     * @param  ?EventWalkInCodeYours  $yours  What the code is to the caller: whether they may register with it now, what is missing, and what they have still to sign. Given by the read alone, to a caller who is signed in.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $eventId,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $expiresAt,
        public EventWalkInCodeStatus $status,
        #[MayBeLeftOut] public ?string $secret = null,
        #[MayBeLeftOut] public ?PersonSummary $createdBy = null,
        #[MayBeLeftOut] public ?EventWalkInCodeRegistration $registration = null,
        #[MayBeLeftOut] public ?EventWalkInCodeYours $yours = null,
    ) {}
}
