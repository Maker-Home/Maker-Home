<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;

/**
 * A call to buy seats at a session (docs/design.md EVT-4, R524): the session; the buyer signed in and the
 * other people on record they register, or what a buyer nobody signed in typed of themselves and their
 * children; whether the buyer takes a seat; the caller's address the purchase is counted by; and the
 * earlier purchase a buyer nobody signed in replaces, its secret proven; and the walk-in code a
 * person let in at the door buys their seats with, for themselves and the people they register with them (EVT-40).
 */
final readonly class SessionPurchaseAsk
{
    /**
     * @param  Session  $session  The session.
     * @param  ?Person  $buyer  The buyer signed in; null for a buyer nobody signed in.
     * @param  bool  $attends  Whether the buyer takes a seat.
     * @param  list<Person>  $attendees  The other people on record a buyer signed in registers.
     * @param  ?string  $name  The name a buyer nobody signed in typed.
     * @param  ?string  $email  The email a buyer nobody signed in typed.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth they typed; null for none.
     * @param  list<TypedChild>  $typedChildren  The children they typed.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @param  int  $guestCount  How many guests the buyer brings, 0 to 8.
     * @param  ?Purchase  $replacing  The earlier purchase of seats at the session whose secret the caller proved; null for none.
     * @param  ?SessionWaitlistEntry  $waitlistEntry  The place on the waitlist whose offered seat the purchase takes; null for none.
     * @param  ?WalkInCode  $walkInCode  The walk-in code the buyer is let in with, its secret proven; null for none.
     * @param  list<?string>  $pricingLevelIds  The pricing level of each person's seat, in the order they are seated: the buyer's where they attend, then each other person's; null, or none given, where the session offers one level (EVT-43).
     */
    public function __construct(
        public Session $session,
        public ?Person $buyer,
        public bool $attends,
        public array $attendees,
        public ?string $name,
        public ?string $email,
        public ?\DateTimeImmutable $dateOfBirth,
        public array $typedChildren,
        public string $callerAddress,
        public int $guestCount = 0,
        public ?Purchase $replacing = null,
        public ?SessionWaitlistEntry $waitlistEntry = null,
        public ?WalkInCode $walkInCode = null,
        public array $pricingLevelIds = [],
    ) {}

    /**
     * The level named for each person seated, in order, null where none was named.
     *
     * @return list<?string>|null The ids; null where more were sent than people are seated.
     */
    public function levelIds(): ?array
    {
        $people = ($this->attends ? 1 : 0) + count($this->attendees) + count($this->typedChildren);
        if (count($this->pricingLevelIds) > $people) {
            return null;
        }

        return array_pad($this->pricingLevelIds, $people, null);
    }

    /**
     * How many seats it asks: the buyer's where they attend, one for each other person, and one for each guest.
     */
    public function seats(): int
    {
        return ($this->attends ? 1 : 0) + count($this->attendees) + count($this->typedChildren) + $this->guestCount;
    }
}
