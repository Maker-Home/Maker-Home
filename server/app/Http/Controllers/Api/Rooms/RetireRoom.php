<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rooms;

use App\Http\Resources\Rooms\Room;
use App\Models\Rooms\Room as RoomRecord;
use App\Services\Rooms\Rooms;

/**
 * Retire a room (docs/design.md EVT-25): from now on it is listed nowhere and offered to no new event. It
 * is kept, and the events that name it go on showing its name, so retiring is never refused for them. A
 * room retired already is answered as it is, as the first call answered it.
 */
final readonly class RetireRoom
{
    /**
     * @param  Rooms  $rooms  The rooms.
     */
    public function __construct(private Rooms $rooms) {}

    /**
     * Retire it.
     *
     * @param  RoomRecord  $roomId  The room the path names, retired or not.
     */
    public function __invoke(RoomRecord $roomId): Room
    {
        return Room::of($this->rooms->retire($roomId));
    }
}
