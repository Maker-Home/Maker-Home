<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventChangeRequests\DecideEventChangeRequestRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Approve a request to move or cancel a class (docs/design.md EVT-8, EVT-11, EVT-25): the move or the
 * cancel is made as an admin's own is, everyone registered is told and refunds are made where owed, and the
 * instructor is told it is done. A move to a time its area is held is answered as a double booking, and
 * made only where the admin says to make it anyway. The admin may give the words everyone registered is
 * told. It is decided by a person, who also holds what the move or the cancel itself asks.
 */
final readonly class ApproveEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Approves it.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who approves it.
     * @param  PermissionAnswer  $permissions  Whether the caller may make the move or the cancel itself.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Approve it.
     *
     * @param  DecideEventChangeRequestRequest  $request  Whether a double booking is made, and the words.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal: `permissionMissing` for a caller who may not move or
     *                                    cancel a class; `changeRequestDecided`; `areaClash`; `eventEnded`;
     *                                    `eventCanceled`; `malformed`, `unknownReference` or
     *                                    `meetingHasAttendance` for a move the class can no longer take,
     *                                    each naming no field.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(DecideEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->forOperation($caller, Permission::EventsEventManage);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $signedIn = $caller->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.changeRequest.decide is for a person: the permission step refuses a call without one.');
        $approved = $this->requests->approve($eventChangeRequestId, $by, $request->allowDoubleBooking(), $request->reason());

        return $approved instanceof Refusal ? $approved : $this->answers->of([$approved])[0];
    }
}
