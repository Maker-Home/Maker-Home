<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An event's times and place as a caller sent them (docs/design.md EVT-8, EVT-25), each null where it was not
 * sent and stays: its start, its end, the areas it books and where it is, and why it moved, which a published
 * event gives.
 */
final readonly class EventSchedule
{
    /**
     * @param  ?\DateTimeImmutable  $startsAt  Its start, in UTC; null where it stays.
     * @param  ?\DateTimeImmutable  $endsAt  Its end, in UTC; null where it stays, or keeps the event's length after a start sent.
     * @param  ?list<BookedAreaInput>  $areas  The areas it books, in order; null where they stay.
     * @param  ?EventPlaceInput  $place  Where it is; null where it stays.
     * @param  ?string  $reason  Why it moved; null where none is given.
     */
    public function __construct(
        public ?\DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public ?array $areas,
        public ?EventPlaceInput $place,
        public ?string $reason,
    ) {}

    /**
     * Whole times, place and reason, as a move asked of an admin names them.
     *
     * @param  EventTimesInput  $times  The start, the end and the areas.
     * @param  EventPlaceInput  $place  Where it is.
     * @param  ?string  $reason  Why it moved; null for none.
     */
    public static function whole(EventTimesInput $times, EventPlaceInput $place, ?string $reason): self
    {
        return new self($times->startsAt, $times->endsAt, $times->areas, $place, $reason);
    }

    /**
     * Whether it changes nothing of the times or the place.
     */
    public function isEmpty(): bool
    {
        return $this->startsAt === null && $this->endsAt === null && $this->areas === null && $this->place === null;
    }

    /**
     * The same change with each moment sent moved, as each other event of a range is given it.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     */
    public function moved(\Closure $move): self
    {
        return new self(
            $this->startsAt === null ? null : $move($this->startsAt),
            $this->endsAt === null ? null : $move($this->endsAt),
            $this->areas === null ? null : array_map(static fn (BookedAreaInput $area): BookedAreaInput => $area->moved($move), $this->areas),
            $this->place,
            $this->reason,
        );
    }
}
