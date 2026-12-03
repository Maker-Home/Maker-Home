<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

/**
 * What a request to move a class asks (docs/design.md EVT-11, EVT-25): every meeting as it would stand,
 * each with its areas.
 */
final readonly class EventChangeRequestMove
{
    /**
     * @param  list<EventChangeRequestMeeting>  $meetings  Every meeting as it would stand, the first first.
     */
    public function __construct(
        public array $meetings,
    ) {}
}
