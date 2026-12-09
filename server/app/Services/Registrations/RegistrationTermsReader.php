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
 * everything to a cancel until the event, as moved, starts, and a registration of a canceled event gives
 * back everything to a cancel at any moment, whoever cancels it. A seat is taken when its registration is
 * made, or, for a registration a purchase made, when that purchase was opened. Worked out from those
 * moments each time it is asked for a registration that is live. A registration canceled already is judged
 * by the terms as they stood when it was canceled: the cancel writes the moment its full refund then ran to
 * ({@see Registration::$full_refund_until}), since an event keeps only its last move and its meetings as
 * they stand now, and that moment is its deadline from then on, whatever the event does afterwards. One
 * canceled before that moment was kept is judged as before it: the event's own terms for a cancel made
 * before the last move, and those worked out from the moments otherwise. Every place that works out what a
 * cancel gives back, whether a cancel came in time, or whether a person may cancel now, asks it here. It
 * reads and never writes, in one statement for any number.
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
            $canceledAt = $registration->canceled_at?->toDateTimeImmutable();
            $movedAt = $event->moved_at?->toDateTimeImmutable();
            $seatTakenAt = $registration->purchase_id === null ? null : ($opened[$registration->purchase_id] ?? null);
            $inTheMove = $canceledAt === null || $movedAt === null || $canceledAt >= $movedAt;
            $held = $this->terms->termsOf($event, $meetings[$event->id] ?? [], $inTheMove ? ($seatTakenAt ?? $registration->created_at->toDateTimeImmutable()) : null);
            $eventCanceledAt = $event->canceled_at?->toDateTimeImmutable();
            $inTheCancel = $eventCanceledAt !== null && ($canceledAt === null || $canceledAt >= $eventCanceledAt);
            $held = $inTheCancel ? $held->givingEverything() : $held;
            $kept = $registration->full_refund_until?->toDateTimeImmutable();
            $terms[$registration->id] = $canceledAt !== null && $kept !== null
                ? new RegistrationTerms($held->closesAt, $kept, $held->startsAt, $held->cancelHoursBefore, $held->refundPercentAfter, $held->byTheOrganization, $held->closesHoursBefore)
                : $held;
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
