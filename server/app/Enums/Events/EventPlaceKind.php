<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Where an event is (docs/design.md EVT-29).
 */
enum EventPlaceKind: string
{
    /** In a room, which the event holds for its meetings. */
    case Room = 'room';

    /** Online, at a link given to admins alone. */
    case Online = 'online';

    /** At a place that is no room, said in one line of words. It holds no room. */
    case Elsewhere = 'elsewhere';
}
