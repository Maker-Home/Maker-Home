<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Http\Resources\Calendar\CalendarNamed;
use App\Support\Contract\MayBeLeftOut;

/**
 * What a request to move a class asks (docs/design.md EVT-11): every meeting as it would stand, another
 * area, or both.
 */
final readonly class EventChangeRequestMove
{
    /**
     * @param  ?list<EventChangeRequestMeeting>  $meetings  Every meeting as it would stand, the first first; left out where the times stay.
     * @param  ?CalendarNamed  $area  The area it would be held in, by its id and name; left out where the place stays.
     */
    public function __construct(
        #[MayBeLeftOut] public ?array $meetings,
        #[MayBeLeftOut] public ?CalendarNamed $area,
    ) {}
}
