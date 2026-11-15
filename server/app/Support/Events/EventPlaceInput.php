<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPlaceKind;

/**
 * A place as a caller sent it (docs/design.md EVT-29): its kind, and the room's public id, the link or the
 * words, which the events part resolves to an {@see EventPlace}.
 */
final readonly class EventPlaceInput
{
    /**
     * @param  EventPlaceKind  $kind  Which of the three.
     * @param  ?string  $roomId  The room's public id, for a room.
     * @param  ?string  $onlineLink  The link, for an online event.
     * @param  ?string  $words  The words, for a place elsewhere.
     */
    public function __construct(
        public EventPlaceKind $kind,
        public ?string $roomId = null,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {}
}
