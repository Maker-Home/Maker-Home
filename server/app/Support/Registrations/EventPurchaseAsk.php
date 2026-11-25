<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventWaitlistEntry;
use App\Models\Registrations\EventWalkInCode;

/**
 * A call to buy seats at an event (docs/design.md EVT-4, R524): the event; the buyer signed in and the
 * other people on record they register, or what a buyer nobody signed in typed of themselves and their
 * children; whether the buyer takes a seat; the caller's address the purchase is counted by; and the
 * earlier purchase a buyer nobody signed in replaces, its secret proven; and the event walk-in code a
 * person let in at the door buys their seats with, for themselves and the people they register with them (EVT-40).
 */
final readonly class EventPurchaseAsk
{
    /**
     * @param  Event  $event  The event.
     * @param  ?Person  $buyer  The buyer signed in; null for a buyer nobody signed in.
     * @param  bool  $attends  Whether the buyer takes a seat.
     * @param  list<Person>  $attendees  The other people on record a buyer signed in registers.
     * @param  ?string  $name  The name a buyer nobody signed in typed.
     * @param  ?string  $email  The email a buyer nobody signed in typed.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth they typed; null for none.
     * @param  list<TypedChild>  $typedChildren  The children they typed.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @param  int  $guestCount  How many guests the buyer brings, 0 to 8.
     * @param  ?Purchase  $replacing  The earlier purchase of seats at the event whose secret the caller proved; null for none.
     * @param  ?EventWaitlistEntry  $waitlistEntry  The place on the waitlist whose offered seat the purchase takes; null for none.
     * @param  ?EventWalkInCode  $walkInCode  The event walk-in code the buyer is let in with, its secret proven; null for none.
     */
    public function __construct(
        public Event $event,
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
        public ?EventWaitlistEntry $waitlistEntry = null,
        public ?EventWalkInCode $walkInCode = null,
    ) {}

    /**
     * How many seats it asks: the buyer's where they attend, one for each other person, and one for each guest.
     */
    public function seats(): int
    {
        return ($this->attends ? 1 : 0) + count($this->attendees) + count($this->typedChildren) + $this->guestCount;
    }
}
