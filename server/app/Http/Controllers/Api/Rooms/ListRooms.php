<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rooms;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Rooms\Room;
use App\Http\Resources\Rooms\RoomList;
use App\Services\Rooms\Rooms;
use App\Support\Refusal;

/**
 * List the rooms events are held in (docs/design.md EVT-25): those not retired, by name. A retired room is
 * listed nowhere, so it is offered to no new event.
 */
final readonly class ListRooms
{
    /**
     * @param  Rooms  $rooms  The rooms.
     */
    public function __construct(private Rooms $rooms) {}

    /**
     * One page of the rooms.
     *
     * @param  PagedListRequest  $request  The page.
     * @return RoomList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): RoomList|Refusal
    {
        $page = $this->rooms->inUse($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new RoomList(array_map(Room::of(...), $page->items), $page->nextCursor);
    }
}
