<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * A session's times as a caller sent them (docs/design.md EVT-1, EVT-25): its start, its end, which may be left
 * out where a length gives it, and the areas it books, in the order named.
 */
final readonly class SessionTimesInput
{
    /**
     * @param  \DateTimeImmutable  $startsAt  Its start, in UTC.
     * @param  ?\DateTimeImmutable  $endsAt  Its end, in UTC; null for the start and the length it takes.
     * @param  list<BookedAreaInput>  $areas  The areas it books, for a session in areas; none for another place.
     */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public array $areas = [],
    ) {}

    /**
     * The same times moved, its areas' parts with it, by one move of a moment.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     */
    public function moved(\Closure $move): self
    {
        return new self($move($this->startsAt), $this->endsAt === null ? null : $move($this->endsAt), array_map(static fn (BookedAreaInput $area): BookedAreaInput => $area->moved($move), $this->areas));
    }
}
