<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An area of a meeting as a caller sent it (docs/design.md EVT-25): the area's public id, and the part of
 * the meeting it is held for, both moments or neither, neither meaning the whole meeting.
 */
final readonly class MeetingAreaInput
{
    /**
     * @param  string  $areaId  The area's public id.
     * @param  ?\DateTimeImmutable  $startsAt  The start of the part, in UTC; null for the whole meeting.
     * @param  ?\DateTimeImmutable  $endsAt  The end of the part, in UTC; null for the whole meeting.
     */
    public function __construct(
        public string $areaId,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
    ) {}
}
