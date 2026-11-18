<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of an event's walk-in codes (docs/design.md EVT-40), newest first.
 */
final readonly class EventWalkInCodeList
{
    /**
     * @param  list<EventWalkInCode>  $items  The codes.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
