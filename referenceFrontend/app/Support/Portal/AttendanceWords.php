<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Attendance;
use App\ApiClient\Registration;

/**
 * How a person's own registration says they came (docs/design.md POR-8, EVT-9, EVT-10): "Checked in
 * 6:02 PM", "Completed" and "No-show", each only where the registration answers it.
 */
final class AttendanceWords
{
    /**
     * The words, in that order; none where the registration answers none.
     *
     * @param  Registration  $registration  The registration, as the server answers it to its person.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the time is told.
     * @return list<string>
     */
    public static function of(Registration $registration, \DateTimeZone $zone): array
    {
        $words = [];
        if ($registration->checkedInAt !== null) {
            $words[] = 'Checked in '.$registration->checkedInAt->setTimezone($zone)->format('g:i A');
        }
        if ($registration->completedAt !== null) {
            $words[] = 'Completed';
        }
        if ($registration->attendance === Attendance::NoShow) {
            $words[] = 'No-show';
        }

        return $words;
    }
}
