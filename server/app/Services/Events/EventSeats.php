<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\SettingsReader;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventSeatsStanding;
use App\Http\Resources\Calendar\CalendarSeats;
use App\Models\Events\Event;
use App\Support\Events\EventRuleSet;
use App\Support\Events\EventsSettings;
use App\Support\Events\SeatsTaken;

/**
 * The one decider of an event's seats (docs/design.md EVT-6; decision 11 of the plan): the seats left are
 * the limit less the seats taken, which {@see SeatsTaken} sums, never below none, and how the seats stand
 * follows from them and the setting for few. The limit is as {@see EventRules} reads it, a class's its
 * course's at this moment, so a limit lowered below what is sold leaves the event full and takes nothing
 * from anyone. Nothing of it is stored.
 */
final readonly class EventSeats
{
    /**
     * @param  SeatsTaken  $taken  What takes a seat.
     * @param  SettingsReader  $settings  At how many seats left the seats stand as few.
     */
    public function __construct(
        private SeatsTaken $taken,
        private SettingsReader $settings,
    ) {}

    /**
     * How the seats of some events stand now.
     *
     * @param  list<Event>  $events  The events.
     * @param  array<int, EventRuleSet>  $rules  What each is, by the events' row keys, as {@see EventRules} reads it: a class's seats are its course's.
     * @return array<int, CalendarSeats> By the events' row keys.
     */
    public function of(array $events, array $rules): array
    {
        $taken = $this->taken->of(array_map(static fn (Event $event): int => $event->id, $events));
        $few = $this->settings->integer(EventsSettings::FEW_SEATS);
        $seats = [];
        foreach ($events as $event) {
            $seats[$event->id] = self::standing($event, $rules[$event->id]->seats, $taken[$event->id] ?? 0, $few);
        }

        return $seats;
    }

    /**
     * How one event's seats stand with so many taken.
     *
     * @param  Event  $event  The event.
     * @param  ?int  $limit  Its seats as read now; null for no limit.
     * @param  int  $taken  The seats taken, which may be more than the limit where it was lowered.
     * @param  int  $few  At how many seats left they stand as few.
     */
    public static function standing(Event $event, ?int $limit, int $taken, int $few): CalendarSeats
    {
        if ($event->registration !== EventRegistration::Here) {
            return new CalendarSeats(null, null, EventSeatsStanding::NotNeeded);
        }
        if ($limit === null) {
            return new CalendarSeats(null, null, EventSeatsStanding::NoLimit);
        }
        $left = max(0, $limit - max(0, $taken));

        return new CalendarSeats($limit, $left, match (true) {
            $left === 0 => EventSeatsStanding::Full,
            $left <= $few => EventSeatsStanding::Few,
            default => EventSeatsStanding::Many,
        });
    }
}
