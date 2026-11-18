<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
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
 * made only where the admin says to make it anyway.
 */
final readonly class ApproveEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Approves it.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who approves it.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Approve it.
     *
     * @param  DecideEventChangeRequestRequest  $request  Whether a double booking is made.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal: `changeRequestDecided`; `areaClash`; `eventEnded`;
     *                                    `eventCanceled`; `malformed` or `unknownReference` for a move the
     *                                    class can no longer take.
     */
    public function __invoke(DecideEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        $approved = $this->requests->approve($eventChangeRequestId, $by, $request->allowDoubleBooking());

        return $approved instanceof Refusal ? $approved : $this->answers->of([$approved])[0];
    }
}
