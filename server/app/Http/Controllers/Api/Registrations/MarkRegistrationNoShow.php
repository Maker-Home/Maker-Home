<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Registrations\Registrant;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWriter;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Mark a person a no-show at a meeting of a class, there and then (docs/design.md EVT-9), from the roster
 * of the teacher card or the roster's page: a registration confirmed, at a meeting of its class whose day
 * has come, where the person is not checked in. The mark changes nothing of whether they attended, and a
 * check-in at that meeting clears it. A repeat is answered as it stands. Once attendance is submitted only
 * an admin who manages events marks one. The answer is the person's row of the roster.
 */
final readonly class MarkRegistrationNoShow
{
    /**
     * @param  CheckIns  $checkIns  Marks it.
     * @param  RegistrationResources  $resources  The roster's row.
     * @param  RosterAuthorization  $authorization  Whether the caller manages events, and reads the roster whole.
     * @param  ResponseWriter  $writer  Writes the check-in a refusal carries.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
        private ResponseWriter $writer,
    ) {}

    /**
     * Mark it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @param  EventMeeting  $meetingId  The meeting the path names.
     * @return Registrant|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid` saying which;
     *                            `alreadyCheckedIn` carrying the check-in.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId, EventMeeting $meetingId): Registrant|Refusal
    {
        $caller = Caller::of($request);
        $event = $this->checkIns->eventOfRegistration($eventRegistrationId);
        $withheld = $this->authorization->withheld($request, $event, $eventRegistrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        $done = $this->checkIns->markNoShow($eventRegistrationId, $meetingId, $this->authorization->manages($caller, $event));
        if ($done instanceof Refusal) {
            $found = $done->code === RefusalCode::AlreadyCheckedIn ? $this->checkIns->at($eventRegistrationId, $meetingId) : null;

            return $found === null ? $done : new Refusal($done->code, $done->message, $done->devMessage, checkIn: $this->writer->fields($this->resources->checkIns($event, [$found])[0], $caller));
        }

        return $this->resources->registrants($event, [$this->checkIns->fresh($eventRegistrationId)], $this->authorization->whole($caller), $caller)[0];
    }
}
