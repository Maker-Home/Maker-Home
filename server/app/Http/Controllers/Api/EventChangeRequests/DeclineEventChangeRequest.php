<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\EventChangeRequests\DeclineEventChangeRequestRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline a request to move or cancel a class (docs/design.md EVT-11), with words the instructor is told.
 * Nothing of the class changes.
 */
final readonly class DeclineEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Declines it.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who declines it.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineEventChangeRequestRequest  $request  Why.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal with code `changeRequestDecided`.
     */
    public function __invoke(DeclineEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        $declined = $this->requests->decline($eventChangeRequestId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
