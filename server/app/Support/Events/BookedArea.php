<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An area an event books, resolved (docs/design.md EVT-25): the area's row key and the part of the event it
 * is held for, both moments or neither, neither meaning the whole event. The span it holds is worked out
 * from the event's at each use, never stored.
 */
final readonly class BookedArea
{
    /**
     * @param  int  $areaKey  The area's row key.
     * @param  ?\DateTimeImmutable  $startsAt  The start of the part; null for the whole event.
     * @param  ?\DateTimeImmutable  $endsAt  The end of the part, later than its start; null for the whole event.
     *
     * @throws \InvalidArgumentException When only one of the two is given, or the end is not later than the start.
     */
    public function __construct(
        public int $areaKey,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
    ) {
        if (($startsAt === null) !== ($endsAt === null) || ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt)) {
            throw new \InvalidArgumentException('A part has a start and a later end, or neither.');
        }
    }

    /**
     * The span the area is held for in an event: its part, else the event's own, held by the event's holder.
     *
     * @param  TimeSpan  $event  The event's span.
     */
    public function spanIn(TimeSpan $event): TimeSpan
    {
        return $this->startsAt === null || $this->endsAt === null ? $event : new TimeSpan($this->startsAt, $this->endsAt, $event->holder);
    }

    /**
     * The same area with its part moved, as an event moved to another day moves it.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     */
    public function moved(\Closure $move): self
    {
        return $this->startsAt === null || $this->endsAt === null ? $this : new self($this->areaKey, $move($this->startsAt), $move($this->endsAt));
    }

    /**
     * Whether it names the same area for the same part as another.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        return $this->areaKey === $other->areaKey && $this->startsAt == $other->startsAt && $this->endsAt == $other->endsAt;
    }
}
