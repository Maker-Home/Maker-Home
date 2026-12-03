<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * A meeting as a caller sent it (docs/design.md EVT-15, EVT-25): the meeting it keeps, where it moves one
 * the event has, its start, its end, which may be left out where the event has a length, and the areas it
 * is held in, in the order named.
 */
final readonly class MeetingInput
{
    /**
     * @param  ?string  $id  The public id of a meeting of the event that this one moves; null for a new one.
     * @param  \DateTimeImmutable  $startsAt  Its start, in UTC.
     * @param  ?\DateTimeImmutable  $endsAt  Its end, in UTC; null for the start and the event's length.
     * @param  list<MeetingAreaInput>  $areas  The areas it is held in, for an event in areas; none for another place.
     */
    public function __construct(
        public ?string $id,
        public \DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public array $areas = [],
    ) {}
}
