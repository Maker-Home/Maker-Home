<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * One area a meeting is held in, as the API gives it (docs/design.md EVT-25): the area, by its id and name,
 * and the part of the meeting it is held for, or null times for the whole meeting.
 */
final readonly class MeetingArea
{
    /**
     * @param  Reference  $area  The area.
     * @param  ?\DateTimeInterface  $startsAt  The start of the part it is held for; null for the whole meeting.
     * @param  ?\DateTimeInterface  $endsAt  The end of the part; null for the whole meeting.
     */
    public function __construct(
        #[References('area')] public Reference $area,
        public ?\DateTimeInterface $startsAt,
        public ?\DateTimeInterface $endsAt,
    ) {}
}
