<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rooms;

use App\Http\Requests\Rooms\CreateRoomRequest;
use App\Http\Resources\Rooms\Room;
use App\Services\Rooms\Rooms;

/**
 * Make a room events are held in (docs/design.md EVT-25, OPS-9): a name, whatever the organization calls
 * the place. It states no capacity. The idempotency key is required, so a room sent twice is made once.
 */
final readonly class CreateRoom
{
    /**
     * @param  Rooms  $rooms  The rooms.
     */
    public function __construct(private Rooms $rooms) {}

    /**
     * Make it.
     *
     * @param  CreateRoomRequest  $request  Its name.
     */
    public function __invoke(CreateRoomRequest $request): Room
    {
        return Room::of($this->rooms->create($request->name()));
    }
}
