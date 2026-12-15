<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Sessions\SessionPlaceType;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionPlaceInput;

/**
 * A place in areas as a fixture names it (docs/design.md EVT-25): the areas a session books for the whole
 * session, given to the session it is made with.
 */
final readonly class AreaPlace
{
    /**
     * @param  list<string>  $areaIds  The areas' public ids, in order, one at least.
     */
    public function __construct(public array $areaIds) {}

    /**
     * The place as the events part takes it.
     */
    public function place(): SessionPlaceInput
    {
        return new SessionPlaceInput(SessionPlaceType::Area);
    }

    /**
     * The areas, each for the whole session, as a session is sent with them.
     *
     * @return list<BookedAreaInput>
     */
    public function areaInputs(): array
    {
        return array_map(static fn (string $areaId): BookedAreaInput => new BookedAreaInput($areaId), $this->areaIds);
    }
}
