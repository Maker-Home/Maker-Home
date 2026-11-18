<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Services\EventGround\EventTermsReader;
use App\Support\EventGround\RegistrationTerms;

/**
 * The terms that hold for each registration (docs/design.md EVT-7, EVT-8, P6): the event's own, except that
 * a registration whose seat was taken before the event's last move after it was published gives back
 * everything to a cancel until the event, as moved, starts. A seat is taken when its registration is made,
 * or, for a registration a purchase made, when that purchase was opened. Worked out from those moments each
 * time it is asked, and never stored. Every place that works out what a cancel gives back, or whether a
 * person may cancel now, asks it here. It reads and never writes, in one statement for any number.
 */
final readonly class RegistrationTermsReader
{
    /**
     * @param  EventTermsReader  $terms  The one reader of an event's terms.
     */
    public function __construct(private EventTermsReader $terms) {}

    /**
     * The terms of each registration.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Event>  $events  Their events, by row key.
     * @param  array<int, list<EventMeeting>>  $meetings  Each event's meetings, the first first, by the events' row keys.
     * @return array<int, RegistrationTerms> By the registrations' row keys.
     *
     * @throws \LogicException When a registration's event is not given.
     */
    public function of(array $registrations, array $events, array $meetings): array
    {
        $opened = $this->purchasesOpenedAt($registrations);
        $terms = [];
        foreach ($registrations as $registration) {
            $event = $events[$registration->event_id] ?? null;
            if ($event === null) {
                throw new \LogicException('The terms of a registration are asked with its event.');
            }
            $seatTakenAt = $registration->purchase_id === null ? null : ($opened[$registration->purchase_id] ?? null);
            $terms[$registration->id] = $this->terms->termsOf($event, $meetings[$event->id] ?? [], $seatTakenAt ?? $registration->created_at->toDateTimeImmutable());
        }

        return $terms;
    }

    /**
     * When each purchase that made one of the registrations was opened.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, \DateTimeImmutable> By the purchases' row keys.
     */
    private function purchasesOpenedAt(array $registrations): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (Registration $registration): ?int => $registration->purchase_id, $registrations), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $opened = [];
        foreach (Purchase::query()->whereKey($keys)->get(['id', 'created_at'])->all() as $purchase) {
            $opened[$purchase->id] = $purchase->created_at->toDateTimeImmutable();
        }

        return $opened;
    }
}
