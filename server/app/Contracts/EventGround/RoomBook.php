<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Support\EventGround\RoomFacts;

/**
 * How another part reads a room events are held in (docs/design.md EVT-25): by its public id, or by the
 * row keys an event holds. Both answer a retired room too, since an event that names one keeps it.
 */
interface RoomBook
{
    /**
     * The room a public id names, retired or not.
     *
     * @param  string  $roomId  The room's public id.
     * @return ?RoomFacts The room, with `retired` true where it is retired, or null where the id names no room.
     */
    public function find(string $roomId): ?RoomFacts;

    /**
     * The rooms that row keys name, retired ones included. A key that names no room is not among them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, RoomFacts> Each room by its row key.
     */
    public function byKeys(array $keys): array;
}
