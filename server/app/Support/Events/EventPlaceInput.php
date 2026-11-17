<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPlaceType;

/**
 * A place as a caller sent it (docs/design.md EVT-29): its type, and the area's public id, the link or the
 * words, which the events part resolves to an {@see EventPlace}.
 */
final readonly class EventPlaceInput
{
    /**
     * @param  EventPlaceType  $type  Which of the three.
     * @param  ?string  $areaId  The area's public id, for an area.
     * @param  ?string  $onlineLink  The link, for an online event.
     * @param  ?string  $words  The words, for a place elsewhere.
     */
    public function __construct(
        public EventPlaceType $type,
        public ?string $areaId = null,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {}
}
