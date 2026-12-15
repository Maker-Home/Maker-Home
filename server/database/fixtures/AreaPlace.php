<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Events\EventPlaceType;
use App\Support\Events\BookedAreaInput;
use App\Support\Events\EventPlaceInput;

/**
 * A place in areas as a fixture names it (docs/design.md EVT-25): the areas an event books for the whole
 * event, given to the event it is made with.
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
    public function place(): EventPlaceInput
    {
        return new EventPlaceInput(EventPlaceType::Area);
    }

    /**
     * The areas, each for the whole event, as an event is sent with them.
     *
     * @return list<BookedAreaInput>
     */
    public function areaInputs(): array
    {
        return array_map(static fn (string $areaId): BookedAreaInput => new BookedAreaInput($areaId), $this->areaIds);
    }
}
