<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * When a check-in tablet checks people in at its session (docs/design.md HW-11, EVT-9): the moment check-in is
 * taken without a word, which is the session's start less the organization's minutes, and the moment the
 * tablet stops checking in, which is its end and the time after it that access lasts, as a pass reads it
 * (EVT-35). After that it reaches nothing. Given only to the tablet's own read of itself.
 */
final readonly class HardwareCheckInWindow
{
    /**
     * @param  \DateTimeInterface  $opensAt  From when a check-in is taken. Before this it is refused `tooEarly`, which the tablet never confirms.
     * @param  \DateTimeInterface  $closesAt  Until when the tablet checks in, later than the session's start.
     */
    public function __construct(
        public \DateTimeInterface $opensAt,
        public \DateTimeInterface $closesAt,
    ) {}
}
