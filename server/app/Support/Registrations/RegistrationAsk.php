<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Events\Event;
use App\Models\People\Person;

/**
 * A call to register for an event (docs/design.md EVT-3, AGE-6; proposals N4 to N6 of the plan): the event,
 * the person, the children registered along with them, who registers, the waiver signed in the call, and,
 * for an admin's registration, why and whether it is given at no charge. A person's own registration is
 * paid from the saved method of whoever registers; an admin's never charges anyone.
 */
final readonly class RegistrationAsk
{
    /**
     * @param  Event  $event  The event.
     * @param  Person  $person  The person the call names.
     * @param  list<Person>  $children  The children registered along with them, each one the registrar is guardian of.
     * @param  Person  $registrar  Who registers: the person, their guardian, or an admin.
     * @param  ?WaiverSigning  $waiver  The waiver signed in the call; null for none.
     * @param  ?string  $adminReason  Why an admin registers the person; null for a person's own registration.
     * @param  bool  $withoutCharge  Whether an admin gives it at no charge; an admin's otherwise leaves an invoice to pay.
     *
     * @throws \InvalidArgumentException When a person's own registration is given at no charge, or a child is
     *                                   named twice or is the person.
     */
    public function __construct(
        public Event $event,
        public Person $person,
        public array $children,
        public Person $registrar,
        public ?WaiverSigning $waiver = null,
        public ?string $adminReason = null,
        public bool $withoutCharge = false,
    ) {
        if ($withoutCharge && $adminReason === null) {
            throw new \InvalidArgumentException('Only an admin gives a registration at no charge.');
        }
        $keys = array_map(static fn (Person $person): int => $person->id, [$person, ...$children]);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('Each person is registered once in a call.');
        }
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
}
