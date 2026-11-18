<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Attendance;
use App\ApiClient\Registrant;
use App\ApiClient\Registration;

/**
 * How a person's own registration says they came (docs/design.md POR-8, EVT-9, EVT-10): "Checked in
 * 6:02 PM", "Completed" and "No-show", each only where the registration answers it. The admin's list of
 * an event's registrations says the same words of each ({@see self::ofRegistrant()}).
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

    /**
     * The same words of a registration as an event's list of registrations answers it: "Checked in",
     * "Completed" and "No-show", in that order. The list answers no time of the check-in, so none is said.
     *
     * @param  Registrant  $registrant  The registration, as the event's list answers it.
     * @return list<string>
     */
    public static function ofRegistrant(Registrant $registrant): array
    {
        $words = [];
        if ($registrant->attendance === Attendance::Attended) {
            $words[] = 'Checked in';
        }
        if ($registrant->completedAt !== null) {
            $words[] = 'Completed';
        }
        if ($registrant->attendance === Attendance::NoShow) {
            $words[] = 'No-show';
        }

        return $words;
    }
}
