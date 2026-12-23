<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Where a session is (EVT-29).
 */
enum SessionPlaceType: string
{
    /** In an area of the organization, which the session holds while it lasts. */
    case Area = 'area';

    /** Online, at a link given to admins alone. */
    case Online = 'online';

    /** At a place that is no area of the organization, said in one line of words, holding no area. */
    case Elsewhere = 'elsewhere';
}
