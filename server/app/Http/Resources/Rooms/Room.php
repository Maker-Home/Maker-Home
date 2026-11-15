<?php

declare(strict_types=1);

namespace App\Http\Resources\Rooms;

use App\Models\Rooms\Room as RoomRecord;
use App\Support\PublicId;

/**
 * A room events are held in, as the API gives it (docs/design.md EVT-25): its name and whether it is
 * retired. A retired room is offered to no new event, and the events that name it go on showing its name.
 */
final readonly class Room
{
    /**
     * @param  PublicId  $id  The room's id.
     * @param  string  $name  Its name, whatever the organization calls the place.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a room.
     *
     * @param  RoomRecord  $room  The room, saved.
     */
    public static function of(RoomRecord $room): self
    {
        return new self($room->publicId(), $room->name, $room->retired_at, $room->created_at, $room->updated_at);
    }
}
