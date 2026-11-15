<?php

declare(strict_types=1);

namespace App\Support\EventGround;

/**
 * What the events part knows of a room an event is held in (docs/design.md EVT-25): its name, which is
 * whatever the organization calls the place, and whether it is retired. A retired room stays on the
 * events that name it and is offered to no new event.
 */
final readonly class RoomFacts
{
    /**
     * @param  int  $key  The room's row key, which never leaves the server.
     * @param  string  $id  The room's public id.
     * @param  string  $name  The room's name.
     * @param  bool  $retired  Whether the room is retired.
     */
    public function __construct(
        public int $key,
        public string $id,
        public string $name,
        public bool $retired,
    ) {}
}
