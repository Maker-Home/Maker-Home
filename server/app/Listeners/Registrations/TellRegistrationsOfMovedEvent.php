<?php

declare(strict_types=1);

namespace App\Listeners\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Support\Hooks\HookAnnouncement;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Tells the people registered for an event the organization moved (docs/design.md EVT-8, MSG-2; proposal N8
 * of the plan): the registrations part's listener on `event.changed`, for a change of its meetings or its
 * place. Each registration not canceled is sent the notice Changed, with the new time and place and the
 * reason. Its words say that it may be canceled for a full refund until the event starts only where its own
 * terms say so, for a registration whose seat was taken before the move, and are asked when the notice is
 * sent: a person who registered after the move is told the new time alone. A change of anything else tells
 * nobody. It runs in a worker; each notice is
 * sent once for one move, so a hook delivered twice tells each person once.
 */
final readonly class TellRegistrationsOfMovedEvent implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventChanged;

    /** The fields whose change is a move. */
    private const array MOVES = ['meetings', 'place'];

    /**
     * @param  EventBook  $events  Finds the event.
     * @param  Registrations  $registrations  Its registrations.
     * @param  Dispatcher  $jobs  Pushes each notice.
     */
    public function __construct(
        private EventBook $events,
        private Registrations $registrations,
        private Dispatcher $jobs,
    ) {}

    /**
     * Tell each registration of the move.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the event's public id, and its changed fields say what moved.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        if (array_intersect(self::MOVES, $hook->changedFields) === []) {
            return;
        }
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event === null || $event->canceled_at !== null) {
            return;
        }
        foreach ($this->registrations->liveOf($event) as $registration) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::CHANGED, $registration->public_id, $hook->hookId->value));
        }
    }
}
