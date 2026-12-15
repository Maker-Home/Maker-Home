<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An area an event books as a caller sent it (docs/design.md EVT-25): the area's public id, and the part of
 * the event it is held for, both moments or neither, neither meaning the whole event.
 */
final readonly class BookedAreaInput
{
    /**
     * @param  string  $areaId  The area's public id.
     * @param  ?\DateTimeImmutable  $startsAt  The start of the part, in UTC; null for the whole event.
     * @param  ?\DateTimeImmutable  $endsAt  The end of the part, in UTC; null for the whole event.
     */
    public function __construct(
        public string $areaId,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
    ) {}

    /**
     * The same area with its part moved, as an event moved to another day moves it.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     */
    public function moved(\Closure $move): self
    {
        return new self($this->areaId, $this->startsAt === null ? null : $move($this->startsAt), $this->endsAt === null ? null : $move($this->endsAt));
    }
}
