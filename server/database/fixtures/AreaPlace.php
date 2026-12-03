<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Events\EventPlaceType;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;

/**
 * A place in areas as a fixture names it (docs/design.md EVT-25): the areas every meeting is held in for
 * the whole meeting, given to the meetings it is made with.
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
     * Some meetings, each one that names no area given these areas for the whole meeting.
     *
     * @param  list<MeetingInput>  $meetings  The meetings.
     * @return list<MeetingInput>
     */
    public function meetings(array $meetings): array
    {
        return array_map(fn (MeetingInput $meeting): MeetingInput => $meeting->areas !== [] ? $meeting : new MeetingInput($meeting->id, $meeting->startsAt, $meeting->endsAt, $this->areaInputs()), $meetings);
    }

    /**
     * The areas, each for the whole meeting, as a meeting is sent with them.
     *
     * @return list<MeetingAreaInput>
     */
    public function areaInputs(): array
    {
        return array_map(static fn (string $areaId): MeetingAreaInput => new MeetingAreaInput($areaId), $this->areaIds);
    }
}
