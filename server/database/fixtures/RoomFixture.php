<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Services\Rooms\Rooms;
use App\Support\EventGround\RoomFacts;

/**
 * Rooms for tests and samples (docs/codingStandards.md, Tests), made through the rooms part's service as
 * an operation would make them, never by writing rows.
 *
 * A room's name is a placeholder with a random tail, so what one test makes never meets what another
 * made, and no name of a real place is written here. The caller sets who is acting.
 */
final readonly class RoomFixture
{
    /**
     * @param  Rooms  $rooms  The rooms.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private Rooms $rooms,
        private RandomSource $random,
    ) {}

    /**
     * A room in use.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function room(string $stem = 'Room one'): RoomFacts
    {
        return Rooms::facts($this->rooms->create($stem.' '.bin2hex($this->random->bytes(4))));
    }

    /**
     * A room made and then retired.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function retiredRoom(string $stem = 'Room one'): RoomFacts
    {
        return $this->retire($this->room($stem));
    }

    /**
     * Retire a room this fixture made.
     *
     * @param  RoomFacts  $room  The room.
     *
     * @throws \LogicException When the room is not on record.
     */
    public function retire(RoomFacts $room): RoomFacts
    {
        $record = $this->rooms->record($room->id) ?? throw new \LogicException('The sample room is not on record.');

        return Rooms::facts($this->rooms->retire($record));
    }
}
