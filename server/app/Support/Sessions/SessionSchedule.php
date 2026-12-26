<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * A session's times and place as a caller sent them (EVT-8, EVT-25), each null where the caller left
 * it out and it stays: its start, its end, the areas it books and where it is, and why it moved, which a published
 * session gives. A published session's times and place are given by a move alone, never by its change.
 */
final readonly class SessionSchedule
{
    /**
     * @param  ?\DateTimeImmutable  $startsAt  Its start, in UTC; null where it stays.
     * @param  ?\DateTimeImmutable  $endsAt  Its end, in UTC; null where it stays, or keeps the session's length after a start sent.
     * @param  ?list<BookedAreaInput>  $areas  The areas it books, in order; null where they stay.
     * @param  ?SessionPlaceInput  $place  Where it is; null where it stays.
     * @param  ?string  $reason  Why it moved; null where none is given.
     * @param  bool  $byMove  Whether they are given by a move, which a published session takes; false for a change, which only a session not published takes.
     */
    public function __construct(
        public ?\DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public ?array $areas,
        public ?SessionPlaceInput $place,
        public ?string $reason,
        public bool $byMove,
    ) {}

    /**
     * Whole times, place and reason, as a move asked of an admin names them.
     *
     * @param  SessionTimesInput  $times  The start, the end and the areas.
     * @param  SessionPlaceInput  $place  Where it is.
     * @param  ?string  $reason  Why it moved; null for none.
     */
    public static function whole(SessionTimesInput $times, SessionPlaceInput $place, ?string $reason): self
    {
        return new self($times->startsAt, $times->endsAt, $times->areas, $place, $reason, byMove: true);
    }

    /**
     * The fields it sends of the times and the place, by their names in a request.
     *
     * @return list<string>
     */
    public function sent(): array
    {
        return array_keys(array_filter(['startsAt' => $this->startsAt, 'endsAt' => $this->endsAt, 'areas' => $this->areas, 'place' => $this->place], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Whether it changes nothing of the times or the place.
     */
    public function isEmpty(): bool
    {
        return $this->startsAt === null && $this->endsAt === null && $this->areas === null && $this->place === null;
    }

    /**
     * The same change with each moment sent moved, as each other session of a range is given it.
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
            byMove: $this->byMove,
        );
    }
}
