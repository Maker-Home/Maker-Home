<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of a class's check-ins, newest first (docs/design.md EVT-9).
 */
final readonly class EventCheckInList
{
    /**
     * @param  list<EventCheckIn>  $items  The check-ins of the people the caller is given.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
