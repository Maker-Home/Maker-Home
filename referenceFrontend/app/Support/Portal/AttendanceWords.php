<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Attendance;
use App\ApiClient\Registrant;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationNoShow;

/**
 * How a person's own registration says they came (docs/design.md POR-8, EVT-9, EVT-10, EVT-21): "Checked
 * in 6:02 PM", "Completed" or "Did not complete", and "No-show", each only where the registration answers it; a no-show an admin
 * excused reads "Excused" in its place. The admin's list of
 * a session's registrations says the same words of each ({@see self::ofRegistrant()}).
 */
final class AttendanceWords
{
    /** What a registration marked Did not complete says (EVT-10); its note is never among the words. */
    public const string NOT_COMPLETED = 'Did not complete';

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
        if ($registration->notCompletedAt !== null) {
            $words[] = self::NOT_COMPLETED;
        }
        if ($registration->attendance === Attendance::NoShow) {
            $words[] = $registration->noShow === null ? 'No-show' : self::noShow($registration->noShow);
        }

        return $words;
    }

    /**
     * What a no-show of the person's own says: "No-show", or "Excused" where an admin excused it. The
     * panel of the missed class says the same of the session's `yours.registration.noShow`.
     *
     * @param  RegistrationNoShow  $noShow  The no-show.
     */
    public static function noShow(RegistrationNoShow $noShow): string
    {
        return $noShow->excusedAt !== null ? 'Excused' : 'No-show';
    }

    /**
     * The same words of a registration as a session's list of registrations answers it: "Checked in
     * 6:02 PM", "Completed" or "Did not complete", and "No-show", in that order. Where the person attended with no time of a
     * check-in answered, "Checked in" stands alone. The time is the one its row's check-in carries.
     *
     * @param  Registrant  $registrant  The registration, as the session's list answers it.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the time is told.
     * @return list<string>
     */
    public static function ofRegistrant(Registrant $registrant, \DateTimeZone $zone): array
    {
        $words = [];
        $checkedInAt = $registrant->checkIn?->checkedInAt;
        if ($checkedInAt !== null) {
            $words[] = 'Checked in '.$checkedInAt->setTimezone($zone)->format('g:i A');
        } elseif ($registrant->attendance === Attendance::Attended) {
            $words[] = 'Checked in';
        }
        if ($registrant->completedAt !== null) {
            $words[] = 'Completed';
        }
        if ($registrant->notCompletedAt !== null) {
            $words[] = self::NOT_COMPLETED;
        }
        if ($registrant->attendance === Attendance::NoShow) {
            $words[] = 'No-show';
        }

        return $words;
    }
}
