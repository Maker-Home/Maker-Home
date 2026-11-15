<?php

declare(strict_types=1);

namespace App\Http\Resources\Rooms;

/**
 * One page of the rooms not retired, by name (docs/design.md EVT-25, API-5).
 */
final readonly class RoomList
{
    /**
     * @param  list<Room>  $items  The rooms, by name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
