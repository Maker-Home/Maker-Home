<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Support\PublicId;

/**
 * An event named in another record's answer (docs/design.md EVT-39, ACC-13), as the event a door was kept
 * unlocked for: its id and its title together.
 */
final readonly class EventSummary
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  Its title as people read it.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
