<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\EventState;
use App\ApiClient\ManagedEvent;

/**
 * What an event's page offers, from the state the API answers and whether its last meeting has ended
 * (docs/design.md W-39, W-54, EVT-8, EVT-15; decisions 2, 16, 17 and 25 of the events plan). The state
 * is the server's and is never worked out here from the event's moments. Nothing is offered to a person
 * the API does not say may manage events.
 *
 * A draft is published, given its times and place, canceled or repeated. A published event is moved,
 * with a reason, canceled or repeated, and never made private or taken back. A private event is given
 * its times and place, canceled or repeated, and never published. An event whose last meeting has ended
 * is not moved, published or canceled. A canceled event offers nothing: its page shows why. A state a
 * newer server sends that this frontend does not know offers nothing either.
 */
final readonly class EventActions
{
    /** Whether its facts can be changed. */
    public bool $edit;

    /** Whether it can be published. */
    public bool $publish;

    /** Whether its times and place can be set, a move with a reason for a published event. */
    public bool $meetings;

    /** Whether setting its times is a move of a published event, which asks a reason. */
    public bool $isMove;

    /** Whether it can be canceled. */
    public bool $cancel;

    /** Whether it can be repeated. */
    public bool $repeat;

    /** Whether a new event can be started from it. */
    public bool $startFrom;

    /**
     * @param  ManagedEvent  $event  The event, as readManagedEvent answers it.
     * @param  bool  $mayManage  Whether the API says the person may manage events.
     */
    public function __construct(ManagedEvent $event, bool $mayManage)
    {
        $state = $event->state instanceof EventState ? $event->state : null;
        $open = $mayManage && $state !== null && $state !== EventState::Canceled;
        $running = $open && ! $event->event->over;
        $this->edit = $open;
        $this->publish = $running && $state === EventState::Draft;
        $this->meetings = $running;
        $this->isMove = $state === EventState::Published;
        $this->cancel = $running;
        $this->repeat = $open;
        $this->startFrom = $open;
    }

    /**
     * Whether anything is offered at all.
     */
    public function any(): bool
    {
        return $this->edit || $this->publish || $this->meetings || $this->cancel || $this->repeat || $this->startFrom;
    }
}
