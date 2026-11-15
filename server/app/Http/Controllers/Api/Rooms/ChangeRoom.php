<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rooms;

use App\Http\Requests\Rooms\ChangeRoomRequest;
use App\Http\Resources\Rooms\Room;
use App\Models\Rooms\Room as RoomRecord;
use App\Services\Rooms\Rooms;

/**
 * Rename a room (docs/design.md EVT-25). A retired room is renamed too, since the events that name it go
 * on showing its name. A name that is the one it has changes nothing.
 */
final readonly class ChangeRoom
{
    /**
     * @param  Rooms  $rooms  The rooms.
     */
    public function __construct(private Rooms $rooms) {}

    /**
     * Rename it.
     *
     * @param  ChangeRoomRequest  $request  Its new name.
     * @param  RoomRecord  $roomId  The room the path names, retired or not.
     */
    public function __invoke(ChangeRoomRequest $request, RoomRecord $roomId): Room
    {
        return Room::of($this->rooms->rename($roomId, $request->name()));
    }
}
