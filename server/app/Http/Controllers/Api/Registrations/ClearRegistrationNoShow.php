<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Registrations\Registrant;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear a person's no-show mark at a meeting of a class (docs/design.md EVT-9). One not marked is answered as it
 * stands. Once attendance is submitted only an admin who manages events clears one. The answer is the
 * person's row of the roster.
 */
final readonly class ClearRegistrationNoShow
{
    /**
     * @param  CheckIns  $checkIns  Clears it.
     * @param  RegistrationResources  $resources  The roster's row.
     * @param  RosterAuthorization  $authorization  Whether the caller manages events, and reads the roster whole.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @param  EventMeeting  $meetingId  The meeting the path names.
     * @return Registrant|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid` for a meeting of
     *                            another class.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId, EventMeeting $meetingId): Registrant|Refusal
    {
        $caller = Caller::of($request);
        $event = $this->checkIns->eventOfRegistration($eventRegistrationId);
        $withheld = $this->authorization->withheld($request, $event, $eventRegistrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        $done = $this->checkIns->clearNoShow($eventRegistrationId, $meetingId, $this->authorization->manages($caller, $event));
        if ($done instanceof Refusal) {
            return $done;
        }

        return $this->resources->registrants($event, [$this->checkIns->fresh($eventRegistrationId)], $this->authorization->whole($caller), $caller)[0];
    }
}
