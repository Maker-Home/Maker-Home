<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Registrations\EventCheckIn;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a check-in, which a second tap on a name does (docs/design.md EVT-9): the person is no longer
 * checked in at that meeting, and where it was their last check-in their mark of completion is cleared. Once
 * attendance is submitted only an admin who manages events removes one.
 */
final readonly class RemoveEventCheckIn
{
    /**
     * @param  CheckIns  $checkIns  Removes it.
     * @param  RosterAuthorization  $authorization  Whether the caller is given the person, and manages events.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventCheckIn  $eventCheckInId  The check-in the path names.
     * @return Refusal|null Nothing, or a refusal: `permissionMissing` for a person the caller is not given;
     *                      `attendanceSubmitted`.
     */
    public function __invoke(Request $request, EventCheckIn $eventCheckInId): ?Refusal
    {
        $event = $this->checkIns->eventOf($eventCheckInId);
        $withheld = $this->authorization->withheld($request, $event, $this->checkIns->registrationOf($eventCheckInId));
        if ($withheld !== null) {
            return $withheld;
        }
        $removed = $this->checkIns->remove($eventCheckInId, $this->authorization->manages(Caller::of($request), $event));

        return $removed instanceof Refusal ? $removed : null;
    }
}
