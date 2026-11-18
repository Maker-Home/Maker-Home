<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Services\Purchases\Purchases;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\WaitlistReader;

/**
 * Whether anybody is signed up for a class (docs/design.md EVT-11): the one rule of when an instructor
 * moves or cancels it themselves and when they ask. Somebody is signed up while the class has a
 * registration that is not canceled, confirmed or awaiting payment; a place on its waiting list that has
 * not ended; or a purchase of a seat at it that is open with a charge not settled. Each is asked of the
 * part that works it out already. Asked under the class's lock, the lock that registering, joining the
 * waiting list and starting a purchase each take first, it holds until the caller's transaction ends.
 */
final readonly class ClassSignUps
{
    /**
     * @param  RegistrationReader  $registrations  The registrations not canceled.
     * @param  WaitlistReader  $waitlist  The places on a waiting list not ended.
     * @param  Purchases  $purchases  The purchases open with a charge not settled.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private WaitlistReader $waitlist,
        private Purchases $purchases,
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
        $paying = array_map(static fn (mixed $key): int => (int) $key, $this->purchases->openWithChargeUnderWay()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->whereIn('event_purchases.event_id', $eventKeys)
            ->distinct()->pluck('event_purchases.event_id')->all());

        return array_values(array_unique([...$registered, ...$waiting, ...$paying]));
    }
}
