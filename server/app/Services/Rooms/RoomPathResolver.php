<?php

declare(strict_types=1);

namespace App\Services\Rooms;

use App\Contracts\PathRecordResolver;
use App\Models\Rooms\Room;

/**
 * Resolves `roomId` in a path (docs/design.md SEC-10, EVT-25): a room by its public id, retired or not,
 * since a retired room is still renamed and retiring it again answers as the first time did. Whether the
 * caller may reach it is the permission function's, asked next.
 */
final readonly class RoomPathResolver implements PathRecordResolver
{
    /**
     * @param  Rooms  $rooms  The rooms.
     */
    public function __construct(private Rooms $rooms) {}

    /**
     * The room an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Room
    {
        return $this->rooms->record($value);
    }
}
