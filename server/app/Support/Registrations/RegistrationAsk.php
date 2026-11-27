<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Support\Memberships\Money;

/**
 * A call to register for an event (docs/design.md EVT-3, AGE-6; proposals N4 to N6 of the plan): the event,
 * the person, the other people registered along with them, who registers, and, for an admin's registration,
 * why and whether it is given at no charge, and how many guests the person brings. Who registers is a
 * person or, for a registration with an admin's reason alone, an integration key given the permission to
 * manage registrations (API-22), and never both. A person's own registration is paid from the saved method of
 * whoever registers; an admin's never charges anyone. Nothing is signed in it: what the event asks is signed on its
 * own (AGR-5). A
 * person let in at the door sends an event walk-in code, its secret proven, which seats them and the people registered with them and no guest, with
 * the amount they were shown, which is all their saved method is charged (EVT-40). A person's own
 * registration may carry a discount code and a donation given once with it (PAY-17, PAY-18); an admin's
 * carries neither.
 */
final readonly class RegistrationAsk
{
    /** What a person is told of an id of `attendeeIds` they may not register, whatever the cause (EVT-3). */
    public const string ATTENDEE_NOT_YOURS = 'You can\'t register that person. You can register the people on your family account and your children.';

    /**
     * @param  Event  $event  The event.
     * @param  Person  $person  The person the call names.
     * @param  list<Person>  $attendees  The other people registered along with them, each one the permission to register is given the registrar for (EVT-3, PRM-15).
     * @param  ?Person  $registrar  Who registers: the person, their guardian, or an admin; null where a key registers.
     * @param  ?string  $adminReason  Why an admin registers the person; null for a person's own registration.
     * @param  bool  $withoutCharge  Whether an admin gives it at no charge; an admin's otherwise leaves an invoice to pay.
     * @param  int  $guestCount  How many guests the person the call names brings, 0 to 8; none is named.
     * @param  ?EventWalkInCode  $walkInCode  The event walk-in code the person registers with, its secret proven; null for none.
     * @param  ?Money  $expectedTotal  What the person was shown the call costs, tax included and their credit taken off, which the call charges or is refused; null where none was sent.
     * @param  ?IntegrationKey  $registrarKey  The integration key that registers, with an admin's reason; null where a person registers.
     * @param  ?string  $discountCode  The discount code the person typed, as typed; null for none.
     * @param  ?string  $donationPriceId  The public id of the donation item's price paid once a donation goes toward, as it arrived; null for no donation.
     * @param  ?Money  $donationAmount  The amount of the donation, where its price has none; null where it has its own, or for no donation.
     * @param  bool  $shownTotalRequired  Whether a call that would charge, or spend credit, must carry the amount the person was shown, as a member's own registration with their saved method must; false where the caller is the system's own.
     * @param  list<?string>  $pricingLevelIds  The pricing level of each person's seat, the person first, then each other person; null, or none given, where the event offers one level (EVT-43).
     *
     * @throws \InvalidArgumentException When a person's own registration is given at no charge, when another person is
     *                                   named twice or is the person, when not exactly one of a person and a
     *                                   key registers, when a key registers without an admin's reason,
     *                                   when an admin's registration carries a discount code or a donation,
     *                                   or when an amount of a donation comes without its price.
     */
    public function __construct(
        public Event $event,
        public Person $person,
        public array $attendees,
        public ?Person $registrar,
        public ?string $adminReason = null,
        public bool $withoutCharge = false,
        public int $guestCount = 0,
        public ?EventWalkInCode $walkInCode = null,
        public ?Money $expectedTotal = null,
        public ?IntegrationKey $registrarKey = null,
        public ?string $discountCode = null,
        public ?string $donationPriceId = null,
        public ?Money $donationAmount = null,
        public bool $shownTotalRequired = false,
        public array $pricingLevelIds = [],
    ) {
        if (($registrar === null) === ($registrarKey === null)) {
            throw new \InvalidArgumentException('A registration is made by a person or by an integration key, and by one of them alone.');
        }
        if ($registrarKey !== null && $adminReason === null) {
            throw new \InvalidArgumentException('An integration key registers a person only as an admin does, with a reason.');
        }
        if ($withoutCharge && $adminReason === null) {
            throw new \InvalidArgumentException('Only an admin gives a registration at no charge.');
        }
        if ($adminReason !== null && ($discountCode !== null || $donationPriceId !== null)) {
            throw new \InvalidArgumentException('An admin\'s registration takes no discount code and no donation.');
        }
        if ($donationAmount !== null && $donationPriceId === null) {
            throw new \InvalidArgumentException('An amount of a donation comes with the price it goes toward.');
        }
        $keys = array_map(static fn (Person $person): int => $person->id, [$person, ...$attendees]);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('Each person is registered once in a call.');
        }
    }

    /**
     * How many seats it asks: one for each person, and one for each guest.
     */
    public function seats(): int
    {
        return count($this->attendees) + 1 + $this->guestCount;
    }

    /**
     * The level named for each person, in the order of {@see people()}, null where none was named.
     *
     * @return list<?string>|null The ids; null where more were sent than people are registered.
     */
    public function levelIds(): ?array
    {
        $people = count($this->attendees) + 1;

        return count($this->pricingLevelIds) > $people ? null : array_pad($this->pricingLevelIds, $people, null);
    }

    /**
     * Everyone registered, the person first.
     *
     * @return list<Person>
     */
    public function people(): array
    {
        return [$this->person, ...$this->attendees];
    }

    /**
     * Who registers for their own registration, whose saved method pays it.
     *
     * @throws \LogicException When a key registers, which is only ever an admin's registration.
     */
    public function ownRegistrar(): Person
    {
        return $this->registrar ?? throw new \LogicException('A key makes no person\'s own registration.');
    }
}
