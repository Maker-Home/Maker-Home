<?php

declare(strict_types=1);

namespace App\Services\Rooms;

use App\Contracts\EventGround\RoomBook;
use App\Models\Rooms\Room;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\EventGround\RoomFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The rooms events are held in (docs/design.md EVT-25, OPS-9): the one place a room is made, renamed,
 * retired, found and listed, and the parts of events' book of rooms ({@see RoomBook}). Who may do so is
 * the permission function's; each change is audited.
 *
 * A room is a name an admin types, whatever the organization calls the place: no name is held here. A
 * room is retired and never deleted, at any time, and retiring asks nothing of the events that name it:
 * a retired room is listed nowhere and offered to no new event, and is still found by its id and by its
 * row, with its name, so those events go on showing it. A retired room may still be renamed, for the
 * same reason. A change takes the room's row for update, so two changes of one room take turns.
 */
final readonly class Rooms implements RoomBook
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment a room is retired.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a room.
     *
     * @param  string  $name  Its name, as an admin typed it.
     */
    public function create(string $name): Room
    {
        return $this->database->transaction(static function () use ($name): Room {
            $room = new Room(['name' => $name, 'retired_at' => null]);
            $room->save();

            return $room;
        });
    }

    /**
     * Rename a room, retired or not. A name that is the one it has writes nothing.
     *
     * @param  Room  $room  The room; it is given the stored values after the change.
     * @param  string  $name  Its new name.
     */
    public function rename(Room $room, string $name): Room
    {
        return $this->database->transaction(static function () use ($room, $name): Room {
            $stored = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            $stored->name = $name;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $room->setRawAttributes($stored->getAttributes(), true);

            return $room;
        });
    }

    /**
     * Retire a room now. A room retired already is left as it is, with the moment it was retired.
     *
     * @param  Room  $room  The room; it is given the stored values after the change.
     */
    public function retire(Room $room): Room
    {
        return $this->database->transaction(function () use ($room): Room {
            $stored = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $room->setRawAttributes($stored->getAttributes(), true);

            return $room;
        });
    }

    /**
     * A room's record by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?Room Null for an id that names no room.
     */
    public function record(string $publicId): ?Room
    {
        return Room::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the rooms not retired, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Room>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function inUse(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Room::query()->whereNull('retired_at')->orderBy('name')->orderBy('id');

        /** @var Page<Room>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A room by its public id, retired or not, as the parts of events read it.
     *
     * @param  string  $roomId  The public id as it arrived.
     * @return ?RoomFacts Null only for an id that names no room.
     */
    #[\Override]
    public function find(string $roomId): ?RoomFacts
    {
        $room = $this->record($roomId);

        return $room === null ? null : self::facts($room);
    }

    /**
     * The rooms of some row keys, retired ones included, as the parts of events read them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, RoomFacts> By row key, lowest first; a key that names no room is left out.
     */
    #[\Override]
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (Room::query()->whereIn('id', array_values(array_unique($keys)))->orderBy('id')->get() as $room) {
            $found[$room->id] = self::facts($room);
        }

        return $found;
    }

    /**
     * A room's facts, as the parts of events read them.
     *
     * @param  Room  $room  The room, saved.
     */
    public static function facts(Room $room): RoomFacts
    {
        return new RoomFacts($room->id, $room->public_id, $room->name, $room->retired_at !== null);
    }
}
