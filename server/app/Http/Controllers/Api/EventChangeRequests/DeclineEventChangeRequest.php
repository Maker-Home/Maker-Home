<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventChangeRequests\DeclineEventChangeRequestRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline a request to move or cancel a class (docs/design.md EVT-11), with words the instructor is told.
 * Nothing of the class changes. It is decided by a person, who also holds what the move or the cancel
 * itself asks.
 */
final readonly class DeclineEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Declines it.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who declines it.
     * @param  PermissionAnswer  $permissions  Whether the caller may move or cancel a class.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineEventChangeRequestRequest  $request  Why.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal: `permissionMissing` for a caller who may not move or
     *                                    cancel a class; `changeRequestDecided`.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(DeclineEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->forOperation($caller, Permission::EventsEventManage);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $signedIn = $caller->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.changeRequest.decide is for a person: the permission step refuses a call without one.');
        $declined = $this->requests->decline($eventChangeRequestId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
