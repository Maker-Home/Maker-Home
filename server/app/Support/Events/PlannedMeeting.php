<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * A meeting as it is to be written (docs/design.md EVT-15, EVT-25): its span, and the areas it is held in,
 * in the order named. {@see MeetingSpan} stays blind to areas (section 22.2); this carries both.
 */
final readonly class PlannedMeeting
{
    /**
     * @param  MeetingSpan  $span  Its start and end, with its holder.
     * @param  list<MeetingArea>  $areas  The areas it is held in; none for a place that holds no area.
     */
    public function __construct(
        public MeetingSpan $span,
        public array $areas = [],
    ) {}

    /**
     * The spans some meetings hold in each area they name: each area's part, else the meeting's span, with
     * the meeting's holder. An area named twice on one meeting gives both spans.
     *
     * @param  list<self>  $meetings  The meetings.
     * @return array<int, list<MeetingSpan>> By the area's row key, in key order.
     */
    public static function wantedByArea(array $meetings): array
    {
        $wanted = [];
        foreach ($meetings as $meeting) {
            foreach ($meeting->areas as $area) {
                $wanted[$area->areaKey][] = $area->spanIn($meeting->span);
            }
        }
        ksort($wanted);

        return $wanted;
    }

    /**
     * The same meeting moved: its span and each area's part, by one move of a moment, with another holder.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     * @param  int  $holder  The holder of the moved span.
     */
    public function moved(\Closure $move, int $holder): self
    {
        return new self(new MeetingSpan($move($this->span->start), $move($this->span->end), $holder), array_map(static fn (MeetingArea $area): MeetingArea => $area->moved($move), $this->areas));
    }
}
