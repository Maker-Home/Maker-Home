<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Sessions\Attendance;

/**
 * How a registration stands for attendance (docs/design.md EVT-9, EVT-10), as worked out from its check-ins
 * and no-show marks.
 */
final readonly class RegistrationAttendance
{
    /**
     * @param  ?Attendance  $attendance  Attended, a no-show, or null while nothing is known.
     * @param  ?\DateTimeImmutable  $checkedInAt  When it was last checked in; null for never.
     * @param  bool  $noShow  Whether it is marked a no-show.
     * @param  bool  $submitted  Whether its session's attendance is submitted.
     */
    public function __construct(
        public ?Attendance $attendance,
        public ?\DateTimeImmutable $checkedInAt,
        public bool $noShow,
        public bool $submitted,
    ) {}
}
