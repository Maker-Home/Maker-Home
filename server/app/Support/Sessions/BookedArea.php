<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * An area a session books, resolved (docs/design.md EVT-25): the area's row key and the part of the session it
 * is held for, both moments or neither, neither meaning the whole session. The span it holds is worked out
 * from the session's at each use, never stored.
 */
final readonly class BookedArea
{
    /**
     * @param  int  $areaKey  The area's row key.
     * @param  ?\DateTimeImmutable  $startsAt  The start of the part; null for the whole session.
     * @param  ?\DateTimeImmutable  $endsAt  The end of the part, later than its start; null for the whole session.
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
     * The span the area is held for in a session: its part, else the session's own, held by the session's holder.
     *
     * @param  TimeSpan  $session  The session's span.
     */
    public function spanIn(TimeSpan $session): TimeSpan
    {
        return $this->startsAt === null || $this->endsAt === null ? $session : new TimeSpan($this->startsAt, $this->endsAt, $session->holder);
    }

    /**
     * The same area with its part moved, as a session moved to another day moves it.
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
