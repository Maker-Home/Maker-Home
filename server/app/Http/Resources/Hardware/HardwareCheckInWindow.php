<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\PublicId;

/**
 * When a check-in tablet checks people in at the meeting of its class whose check-in is open now, the
 * later one where two are open at once, or else the one whose check-in opens next (docs/design.md HW-11,
 * EVT-9): the meeting, the moment check-in at it is taken without a word, which is its start less the
 * organization's minutes, and the moment the tablet stops checking in at it, which is its end and the time
 * after it that access lasts, as a pass reads it (EVT-35). Once a later meeting's check-in opens the
 * tablet checks in at that one, and after the last it reaches nothing. Given only to the tablet's own
 * read of itself.
 */
final readonly class HardwareCheckInWindow
{
    /**
     * @param  PublicId  $meetingId  The meeting a check-in at the tablet names, one of the class's meetings.
     * @param  \DateTimeInterface  $opensAt  From when a check-in at it is taken. Before this it is refused `tooEarly`, which the tablet never confirms.
     * @param  \DateTimeInterface  $closesAt  Until when the tablet checks in at this meeting, later than its start.
     */
    public function __construct(
        public PublicId $meetingId,
        public \DateTimeInterface $opensAt,
        public \DateTimeInterface $closesAt,
    ) {}
}
