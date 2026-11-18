<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Services\Registrations\EventPurchases;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\WaitlistReader;

/**
 * Whether anybody is signed up for a class (docs/design.md EVT-11): the one rule of when an instructor
 * moves or cancels it themselves and when they ask. Somebody is signed up while the class has a
 * registration that is not canceled, confirmed or awaiting payment; a place on its waiting list that has
 * not ended; or a seat at it held by a purchase that is open, paid for yet or not: a purchase being typed,
 * a checkout begun, a charge that failed while the seat is still held, a free seat not yet completed, and
 * a seat taken from the waiting list by opening a purchase. Each is asked of the part that works it out
 * already, the held seats as the seats taken count them, so once a hold runs out it counts no more. Asked under the class's lock, the lock that registering, joining the
 * waiting list and starting a purchase each take first, it holds until the caller's transaction ends.
 */
final readonly class ClassSignUps
{
    /**
     * @param  RegistrationReader  $registrations  The registrations not canceled.
     * @param  WaitlistReader  $waitlist  The places on a waiting list not ended.
     * @param  EventPurchases  $purchases  The seats the open purchases hold.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private WaitlistReader $waitlist,
        private EventPurchases $purchases,
    ) {}

    /**
     * Whether anybody is signed up for one class.
     *
     * @param  int  $eventKey  The class's row key; locked, where the answer must hold.
     */
    public function any(int $eventKey): bool
    {
        return $this->signedUpAt([$eventKey]) !== [];
    }

    /**
     * Which of some classes anybody is signed up for, in three statements however many they are.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return list<int> The row keys of those somebody is signed up for, each once.
     */
    public function signedUpAt(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $registered = array_keys($this->registrations->seatsTaken($eventKeys));
        $waiting = array_keys($this->waitlist->standingAt($eventKeys));
        $held = array_keys($this->purchases->heldSeats($eventKeys));

        return array_values(array_unique([...$registered, ...$waiting, ...$held]));
    }
}
