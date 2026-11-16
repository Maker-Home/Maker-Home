<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of places on waitlists (docs/design.md EVT-31): an event's by joining, or a person's newest first.
 */
final readonly class WaitlistEntryList
{
    /**
     * @param  list<WaitlistEntry>  $items  The places.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
