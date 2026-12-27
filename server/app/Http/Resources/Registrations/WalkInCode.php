<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Registrations\WalkInCodeState;
use App\Http\Requests\Registrations\RegisterForSessionRequest;
use App\Http\Resources\Calendar\Session;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A walk-in code, as the API gives it (EVT-40): the session it lets a person into, when
 * it was made and when it runs out, and where it stands now. Its secret is given once, by the press that
 * makes it, and never again. Who made it, and the registrations made with it, are given to who lists a
 * session's codes. What the code is to the caller is given by the read, to a caller who is signed in; the
 * session itself, and what the caller is charged for its seat, by the read while the code is theirs to use.
 */
#[Example(['id' => 'Bs5kD8tL', 'sessionId' => 'Fy7nG3wR', 'createdAt' => '2030-01-15T14:05:00Z', 'expiresAt' => '2030-05-11T21:00:00Z', 'state' => 'open'])]
final readonly class WalkInCode
{
    /**
     * @param  PublicId  $id  The code's id, which alone is no credential.
     * @param  PublicId  $sessionId  The session it lets a person into.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  WalkInCodeState  $state  Where it stands now: `open` while it still lets a person register with it, `paying` while a person who took its seat pays, `used` once they are on the roster, and `ended` otherwise.
     * @param  ?string  $secret  Its secret, 256 random bits, which with its id is the credential a person registers with: given only by the press that made it, and left out of every other answer.
     * @param  ?Reference  $createdBy  The instructor who made it: in a list of a session's codes alone, and left out to a caller not signed in.
     * @param  ?list<WalkInCodeRegistration>  $registrations  The confirmed registrations made with it, a person's and those of the people they registered with them, in the order made: each one the roster names to the caller, and none before the code is used. In a list of a session's codes alone.
     * @param  ?WalkInCodeYours  $yours  What the code is to the caller: whether they may register with it now, what is missing, and what they have still to sign. Given by the read alone, to a caller who is signed in.
     * @param  ?Session  $session  The session, as reading it by its id answers it whole, a session for members included, since the code lets the caller in: given by the read alone, while the code is `open`, or `paying` or `used` by the caller's own purchase or registration; left out for any other, and for a session that is a draft or private.
     * @param  ?Money  $price  The total the caller is charged for their own one seat with the code, tax included: what the price quote totals for the seat and the materials fee of the pricing level asked, or of the session's first level offered, together, as both ways of registering bill them, for this caller. The seat is the level's member's price to a member signed in, and otherwise its nonmember's, or its member's where it states none. An amount of 0 where there is nothing to pay. Left out wherever the session is left out, and where the price cannot be said now, as where the price quote is refused: no amount is then shown, and the person pays at the checkout, which shows its own total.
     * @param  ?Money  $creditApplied  What of the caller's credit comes off that total: the least of the credit they may spend now and the total, and 0 to a caller who is not signed in. Given wherever the price is.
     * @param  ?Money  $amountDue  What the caller's payment method is charged for the seat: the total less the credit that comes off, which registering with the code sends as expectedTotal. Given wherever the price is.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $sessionId,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $expiresAt,
        public WalkInCodeState $state,
        #[MayBeLeftOut] public ?string $secret = null,
        #[MayBeLeftOut] #[References('person')] public ?Reference $createdBy = null,
        #[MayBeLeftOut] #[AtMost(1, RegisterForSessionRequest::MOST_ATTENDEES)] public ?array $registrations = null,
        #[MayBeLeftOut] public ?WalkInCodeYours $yours = null,
        /** @var ?Session The session, as reading it by its id answers it, given by the read alone while the code lets the caller in; left out otherwise. */
        #[MayBeLeftOut] #[ReadAlone] public ?Session $session = null,
        #[MayBeLeftOut] public ?Money $price = null,
        #[MayBeLeftOut] public ?Money $creditApplied = null,
        #[MayBeLeftOut] public ?Money $amountDue = null,
    ) {}
}
