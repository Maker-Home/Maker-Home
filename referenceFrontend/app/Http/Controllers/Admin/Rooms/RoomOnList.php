<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Rooms;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Room;

/**
 * One room as the API's list answers it (listRooms), found by its id, for the form that renames it: the
 * API reads no single room, so its pages are read in turn until the room is on one. A room that is on
 * no page, a retired one or an id that names none, is not found.
 */
final readonly class RoomOnList
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read before the room is taken as not found. */
    private const int PAGES = 50;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The room.
     *
     * @param  string  $roomId  Its id.
     * @return Room|Refusal|null The room; the API's refusal of the list; null when no page holds it.
     */
    public function find(string $roomId): Room|Refusal|null
    {
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $rooms = $this->api->listRooms($cursor, self::PAGE);
            if ($rooms instanceof Refusal) {
                return $rooms;
            }
            foreach ($rooms->items as $room) {
                if ($room->id === $roomId) {
                    return $room;
                }
            }
            $cursor = $rooms->nextCursor;
            if ($cursor === null) {
                return null;
            }
        }

        return null;
    }
}
