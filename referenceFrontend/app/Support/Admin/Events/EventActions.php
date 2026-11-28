<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventState;

/**
 * What an event's page offers, from the state the API answers and whether its last meeting has ended
 * (docs/design.md W-39, W-54, EVT-8, EVT-15; decisions 2, 16, 17 and 25 of the events plan). The state
 * is the server's and is never worked out here from the event's moments. It asks no permission: the
 * page draws each action it offers disabled for a person the API does not say may manage events.
 *
 * A draft is published, given its times, place and how it repeats on its page, or canceled. A published
 * event is given them too, with a reason where its times or place change, or canceled, and never made
 * private or taken back. A private event is given them, or canceled, and never published. An event whose
 * last meeting has ended is not given times, published or canceled: its page draws them as text. A canceled event offers nothing: its page shows why. A state a
 * newer server sends that this frontend does not know offers nothing either.
 */
final readonly class EventActions
{
    /** Whether its facts can be changed. */
    public bool $edit;

    /** Whether it can be published. */
    public bool $publish;

    /** Whether its times, place and how it repeats can be set on its page, a move with a reason for a published event. */
    public bool $meetings;

    /** Whether it can be canceled. */
    public bool $cancel;

    /** Whether a new event can be started from it. */
    public bool $startFrom;

    /**
     * @param  CalendarEvent  $event  The event, as readEvent answers it.
     */
    public function __construct(CalendarEvent $event)
    {
        $state = $event->state instanceof EventState ? $event->state : null;
        $open = $state !== null && $state !== EventState::Canceled;
        $running = $open && $event->over !== true;
        $this->edit = $open;
        $this->publish = $running && $state === EventState::Draft;
        $this->meetings = $running;
        $this->cancel = $running;
        $this->startFrom = $open;
    }

    /**
     * Whether anything is offered at all.
     */
    public function any(): bool
    {
        return $this->edit || $this->publish || $this->meetings || $this->cancel || $this->startFrom;
    }
}
