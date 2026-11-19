<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Attendance;
use App\ApiClient\CertificationSummary;
use App\ApiClient\EventCheckIn;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantIdentityCheck;
use App\ApiClient\RegistrationState;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Events\RosterLine;

/**
 * An event's roster at one meeting (docs/design.md POR-12, EVT-9, EVT-10), for any page that takes
 * attendance: the registrations the server lists (`listEventRegistrations`), the confirmed ones alone,
 * each with its check-in at the meeting (`listEventCheckIns`), by name; a check-in with no moment of
 * being checked in is a person who arrived and waits on the waiver. A person waiting, held unpaid or
 * canceled is not on it. One page of each is read, as large as a list gives, which holds every seat of a
 * class. Nothing is worked out here that the server does not answer.
 */
final readonly class RosterReader
{
    /** How many are read: one page, as large as a list gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The roster at one meeting.
     *
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  One of its meetings.
     * @return list<RosterLine>|ShownRefusal The lines by name; or the server's refusal of either read,
     *                                       `secondFactorNeeded` among them.
     */
    public function lines(string $eventId, string $meetingId): array|ShownRefusal
    {
        $registrations = $this->api->listEventRegistrations($eventId, null, self::MOST);
        if ($registrations instanceof Refusal) {
            return $this->refusals->forPerson($registrations, 'listEventRegistrations');
        }
        $checkIns = $this->api->listEventCheckIns($eventId, $meetingId, null, self::MOST);
        if ($checkIns instanceof Refusal) {
            return $this->refusals->forPerson($checkIns, 'listEventCheckIns');
        }
        $byRegistration = [];
        foreach ($checkIns->items as $checkIn) {
            $byRegistration[$checkIn->eventRegistrationId] = $checkIn;
        }
        $lines = [];
        foreach ($registrations->items as $registrant) {
            if ($registrant->state === RegistrationState::Confirmed) {
                $lines[] = self::line($registrant, $byRegistration[$registrant->id] ?? null, $meetingId);
            }
        }
        usort($lines, static fn (RosterLine $one, RosterLine $other): int => strnatcasecmp($one->name, $other->name));

        return $lines;
    }

    /**
     * One confirmed person on the roster, as the server lists them.
     *
     * @param  string  $eventId  The event.
     * @param  string  $registrationId  The registration.
     * @return Registrant|ShownRefusal|null The registration; the server's refusal of the read; or null
     *                                      where the roster has no confirmed registration of that id.
     */
    public function registrant(string $eventId, string $registrationId): Registrant|ShownRefusal|null
    {
        $registrations = $this->api->listEventRegistrations($eventId, null, self::MOST);
        if ($registrations instanceof Refusal) {
            return $this->refusals->forPerson($registrations, 'listEventRegistrations');
        }
        foreach ($registrations->items as $registrant) {
            if ($registrant->id === $registrationId && $registrant->state === RegistrationState::Confirmed) {
                return $registrant;
            }
        }

        return null;
    }

    /**
     * One line.
     *
     * @param  Registrant  $registrant  The registration, as the roster lists it.
     * @param  ?EventCheckIn  $checkIn  Its check-in at the meeting; null for none.
     * @param  string  $meetingId  The meeting.
     */
    private static function line(Registrant $registrant, ?EventCheckIn $checkIn, string $meetingId): RosterLine
    {
        return new RosterLine(
            $registrant->id,
            $registrant->person->name,
            $registrant->guestCount,
            $registrant->waiverCurrent !== false,
            $registrant->hasPhoto,
            $checkIn?->id,
            $checkIn?->checkedInAt,
            $checkIn !== null && $checkIn->late,
            $checkIn !== null && $checkIn->leftEarly,
            in_array($meetingId, $registrant->noShowMeetingIds, true),
            $registrant->completedAt !== null,
            $registrant->attendance === Attendance::Attended || $checkIn?->checkedInAt !== null,
            $checkIn !== null && $checkIn->checkedInAt === null,
            array_map(static fn (CertificationSummary $certification): string => $certification->name, $registrant->earnedCertifications),
            $checkIn?->guestsPresent,
            self::identityChecked($registrant->identityCheck),
            $registrant->identityCheck?->hasOrientationPhoto === true,
            $registrant->waiverAddressHint,
            $registrant->waiverGuardianOnRecord === true,
        );
    }

    /**
     * The ID check step as a row draws it: false while the check is needed, true once one is on record,
     * and null where the class asks none, or where none is needed and none is on record, as for a person
     * renewing what they hold.
     *
     * @param  ?RegistrantIdentityCheck  $step  The step, as the roster lists it.
     */
    private static function identityChecked(?RegistrantIdentityCheck $step): ?bool
    {
        return match (true) {
            $step === null => null,
            $step->needed => false,
            $step->checkedAt !== null => true,
            default => null,
        };
    }
}
