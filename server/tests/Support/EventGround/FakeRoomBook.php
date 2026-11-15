<?php

declare(strict_types=1);

namespace Tests\Support\EventGround;

use App\Contracts\EventGround\RoomBook;
use App\Support\EventGround\RoomFacts;
use App\Support\PublicId;

/**
 * The rooms a test adds, for a test of a part that reads rooms through their contract alone. Each room
 * is given the next row key and a random public id, as the rooms part gives them.
 */
final class FakeRoomBook implements RoomBook
{
    /** @var array<int, RoomFacts> Each room added, by its row key. */
    private array $rooms = [];

    /**
     * Add a room.
     *
     * @param  string  $name  Its name: a placeholder, never a real room's.
     * @param  bool  $retired  Whether it is retired.
     * @return RoomFacts The room added.
     */
    public function add(string $name = 'Room one', bool $retired = false): RoomFacts
    {
        $room = new RoomFacts(count($this->rooms) + 1, PublicId::fromBits(random_bytes(16))->value, $name, $retired);
        $this->rooms[$room->key] = $room;

        return $room;
    }

    /**
     * The room a public id names, retired or not.
     *
     * @param  string  $roomId  The room's public id.
     */
    #[\Override]
    public function find(string $roomId): ?RoomFacts
    {
        foreach ($this->rooms as $room) {
            if ($room->id === $roomId) {
                return $room;
            }
        }

        return null;
    }

    /**
     * The rooms that row keys name, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, RoomFacts>
     */
    #[\Override]
    public function byKeys(array $keys): array
    {
        return array_intersect_key($this->rooms, array_flip($keys));
    }
}
