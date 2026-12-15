<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\SessionPurchases;
use App\Services\Registrations\WaitlistReader;

/**
 * Whether anybody is signed up for a class (docs/design.md EVT-11): the one rule of when an instructor
 * moves or cancels it themselves and when they ask. Somebody is signed up while the class has a
 * registration that is not canceled, confirmed or awaiting payment; a place on its waiting list that has
 * not ended; or a seat at it held by a purchase that is open, paid for yet or not: a purchase being typed,
 * a checkout begun, a charge that failed while the seat is still held, a free seat not yet completed, and
 * a seat taken from the waiting list by opening a purchase. Each is asked of the part that works it out
 * already, the held seats as the seats taken count them, so once a hold runs out it counts no more. Asked under the session's lock, the lock that registering, joining the
 * waiting list and starting a purchase each take first, it holds until the caller's transaction ends.
 */
final readonly class SessionSignUps
{
    /**
     * @param  RegistrationReader  $registrations  The registrations not canceled.
     * @param  WaitlistReader  $waitlist  The places on a waiting list not ended.
     * @param  SessionPurchases  $purchases  The seats the open purchases hold.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private WaitlistReader $waitlist,
        private SessionPurchases $purchases,
    ) {}

    /**
     * Whether anybody is signed up for one class.
     *
     * @param  int  $sessionKey  The session's row key; locked, where the answer must hold.
     */
    public function any(int $sessionKey): bool
    {
        return $this->signedUpAt([$sessionKey]) !== [];
    }

    /**
     * Which of some classes anybody is signed up for, in three statements however many they are.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @return list<int> The row keys of those somebody is signed up for, each once.
     */
    public function signedUpAt(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $registered = array_keys($this->registrations->seatsTaken($sessionKeys));
        $waiting = array_keys($this->waitlist->standingAt($sessionKeys));
        $held = array_keys($this->purchases->heldSeats($sessionKeys));

        return array_values(array_unique([...$registered, ...$waiting, ...$held]));
    }
}
