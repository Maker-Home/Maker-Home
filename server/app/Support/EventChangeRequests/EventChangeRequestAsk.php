<?php

declare(strict_types=1);

namespace App\Support\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Support\Events\MeetingInput;

/**
 * What an instructor asks of a class they teach, as sent (docs/design.md EVT-11): to cancel it, or to move
 * it to other meetings, another area or both, and why.
 */
final readonly class EventChangeRequestAsk
{
    /**
     * @param  EventChangeRequestType  $type  Move or cancel.
     * @param  string  $reason  Why, as the admin reads it and, once approved, as people read it on the calendar.
     * @param  ?list<MeetingInput>  $meetings  For a move to other times, every meeting as it would stand; null for none.
     * @param  ?string  $areaId  For a move to another area, that area's public id; null for none.
     */
    public function __construct(
        public EventChangeRequestType $type,
        public string $reason,
        public ?array $meetings = null,
        public ?string $areaId = null,
    ) {}
}
