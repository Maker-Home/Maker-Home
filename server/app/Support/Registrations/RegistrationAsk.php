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
 * the person, the children registered along with them, who registers, and, for an admin's registration,
 * why and whether it is given at no charge, and how many guests the person brings. Who registers is a
 * person or, for a registration with an admin's reason alone, an integration key given the permission to
 * manage registrations (API-22), and never both. A person's own registration is paid from the saved method of
 * whoever registers; an admin's never charges anyone. Nothing is signed in it: the waiver is signed on its
 * own (AGR-5). A
 * person let in at the door sends an event walk-in code, its secret proven, which seats them alone, with
 * the amount they were shown, which is all their saved method is charged (EVT-40).
 */
final readonly class RegistrationAsk
{
    /**
     * @param  Event  $event  The event.
     * @param  Person  $person  The person the call names.
     * @param  list<Person>  $children  The children registered along with them, each one the registrar is guardian of.
     * @param  ?Person  $registrar  Who registers: the person, their guardian, or an admin; null where a key registers.
     * @param  ?string  $adminReason  Why an admin registers the person; null for a person's own registration.
     * @param  bool  $withoutCharge  Whether an admin gives it at no charge; an admin's otherwise leaves an invoice to pay.
     * @param  int  $guestCount  How many guests the person the call names brings, 0 to 8; none is named.
     * @param  ?EventWalkInCode  $walkInCode  The event walk-in code the person registers with, its secret proven; null for none.
     * @param  ?Money  $expectedTotal  What the person was shown the seat with the code costs, tax included, which the call charges or is refused; null without a code.
     * @param  ?IntegrationKey  $registrarKey  The integration key that registers, with an admin's reason; null where a person registers.
     *
     * @throws \InvalidArgumentException When a person's own registration is given at no charge, when a child is
     *                                   named twice or is the person, when not exactly one of a person and a
     *                                   key registers, or when a key registers without an admin's reason.
     */
    public function __construct(
        public Event $event,
        public Person $person,
        public array $children,
        public ?Person $registrar,
        public ?string $adminReason = null,
        public bool $withoutCharge = false,
        public int $guestCount = 0,
        public ?EventWalkInCode $walkInCode = null,
        public ?Money $expectedTotal = null,
        public ?IntegrationKey $registrarKey = null,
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
        $keys = array_map(static fn (Person $person): int => $person->id, [$person, ...$children]);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('Each person is registered once in a call.');
        }
    }

    /**
     * How many seats it asks: one for each person, and one for each guest.
     */
    public function seats(): int
    {
        return count($this->children) + 1 + $this->guestCount;
    }

    /**
     * Everyone registered, the person first.
     *
     * @return list<Person>
     */
    public function people(): array
    {
        return [$this->person, ...$this->children];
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
