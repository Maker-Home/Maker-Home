<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Where an event is (docs/design.md EVT-29, D305).
 */
enum EventPlaceType: string
{
    /** In an area of the organization, which the event holds for its meetings. */
    case Area = 'area';

    /** Online, at a link given to admins alone. */
    case Online = 'online';

    /** At a place that is no area of the organization, said in one line of words. It holds no area. */
    case Elsewhere = 'elsewhere';
}
